<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Order;
use App\Models\Product;
use App\Models\Ingredient;
use App\Models\ActivityLog; 
use App\Exceptions\CheckoutException;
use App\Services\PaymongoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Barryvdh\DomPDF\Facade\Pdf; 
use Illuminate\Support\Facades\Auth;

class OrderController extends Controller
{
    public function index()
    {
        $orders = Order::with('user')->latest()->paginate(10);
        return view('orders.index', compact('orders'));
    }

    public function store(Request $request, PaymongoService $paymongo)
    {
        $request->validate([
            'cart' => 'required|array',
            'cart.*.id' => 'required|exists:products,id',
            'cart.*.quantity' => 'required|integer|min:1',
            'discount' => 'nullable|array',
            'discount.type' => 'nullable|in:fixed,percentage,none',
            'discount.name' => 'nullable|string|max:255',
            'discount.value' => [
                'required_if:discount.type,fixed,percentage',
                'nullable',
                'numeric',
                'min:0',
                Rule::when($request->input('discount.type') === 'percentage', 'max:100'),
            ],
            'cash_tendered' => 'required|numeric|min:0',
            'payment_mode' => 'required|in:cash,gcash,card',
            'customer_name' => 'nullable|string|max:50',
        ]);

        try {
            // Takes the ingredients from stock. Online orders stay 'pending' until PayMongo confirms the payment.
            $order = DB::transaction(fn () => $this->createOrder($request));
        } catch (CheckoutException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'The order could not be saved. Please try again.'], 500);
        }

        if ($order->payment_mode === 'cash') {
            $this->logSale($order);
            return response()->json(['success' => true, 'message' => 'Order complete!', 'order_id' => $order->id]);
        }

        try {
            $session = $paymongo->createSession($order);
            $order->update(['payment_session_id' => $session['id']]);
        } catch (\Throwable $e) {
            report($e);
            $order->transition(['pending'], 'cancelled', returnStock: true);
            return response()->json([
                'success' => false,
                'message' => 'Online payment is not available right now. The order was cancelled; please try again or take cash.',
            ]);
        }

        return response()->json(['success' => true, 'redirect_url' => $session['checkout_url']]);
    }

    private function createOrder(Request $request): Order
    {
        $quantities = [];
        foreach ($request->cart as $item) {
            $quantities[$item['id']] = ($quantities[$item['id']] ?? 0) + $item['quantity'];
        }
        $products = Product::with('ingredients')->findMany(array_keys($quantities))->keyBy('id');

        // 1. Stock check, over the whole cart: two products can use the same ingredient
        $needed = [];
        foreach ($quantities as $productId => $quantity) {
            foreach ($products[$productId]->ingredients as $ingredient) {
                $needed[$ingredient->id] = ($needed[$ingredient->id] ?? 0) + $ingredient->pivot->quantity_needed * $quantity;
            }
        }
        $ingredients = Ingredient::whereKey(array_keys($needed))->orderBy('id')->lockForUpdate()->get();
        foreach ($ingredients as $ingredient) {
            if ($ingredient->stock < $needed[$ingredient->id]) {
                throw new CheckoutException("Not enough {$ingredient->name}! Need {$needed[$ingredient->id]}{$ingredient->unit}, have {$ingredient->stock}.");
            }
        }

        // 2. Totals
        $subtotal = 0;
        foreach ($quantities as $productId => $quantity) {
            $subtotal += $products[$productId]->price * $quantity;
        }

        $discountType = $request->input('discount.type') ?? 'none';
        $discountValue = (float) $request->input('discount.value');
        $discountAmount = match ($discountType) {
            'percentage' => round($subtotal * $discountValue / 100, 2),
            'fixed' => min($discountValue, $subtotal),
            default => 0,
        };
        $total = round($subtotal - $discountAmount, 2);

        $isCash = $request->payment_mode === 'cash';
        $cashTendered = (float) $request->cash_tendered;
        if ($isCash && round($cashTendered, 2) < $total) {
            throw new CheckoutException('Insufficient cash tendered.');
        }

        // 3. Save the order and take the ingredients
        $order = Order::create([
            'user_id' => auth()->id(),
            'customer_name' => $request->customer_name,
            'subtotal' => $subtotal,
            'discount_name' => $discountType === 'none' ? null : ($request->input('discount.name') ?? 'Discount'),
            'discount_amount' => $discountAmount,
            'total_price' => $total,
            'cash_tendered' => $cashTendered,
            'change_amount' => $isCash ? $cashTendered - $total : 0,
            'payment_mode' => $request->payment_mode,
            'status' => $isCash ? 'completed' : 'pending',
            'order_type' => $request->order_type ?? 'dine_in',
        ]);

        foreach ($request->cart as $item) {
            $order->items()->create([
                'product_id' => $item['id'],
                'quantity' => $item['quantity'],
                'price' => $products[$item['id']]->price,
                'modifiers' => $item['modifiers'] ?? null,
            ]);
        }

        foreach ($ingredients as $ingredient) {
            $ingredient->decrement('stock', $needed[$ingredient->id]);
        }

        return $order;
    }

    /**
     * PayMongo sends the customer here after paying. Anyone can open this address,
     * so the order is only completed when PayMongo itself says it was paid.
     */
    public function paymentSuccess(Order $order, PaymongoService $paymongo)
    {
        if ($order->status !== 'pending') {
            return $this->backToOrders($order);
        }

        if (!$order->payment_session_id) {
            return redirect()->route('orders.index')
                ->with('error', "Order #{$order->id} has no online payment to check. Look it up in PayMongo.");
        }

        try {
            $status = $paymongo->sessionStatus($order->payment_session_id);
        } catch (\Throwable $e) {
            report($e);
            return redirect()->route('orders.index')
                ->with('error', "Could not reach PayMongo to check Order #{$order->id}. Please check again in a moment.");
        }

        if ($status !== 'paid') {
            return redirect()->route('orders.index')
                ->with('error', "Order #{$order->id} has not been paid yet.");
        }

        return $this->completePaidOrder($order);
    }

    /**
     * Cancel an unpaid online order and put its ingredients back in stock.
     */
    public function cancelPayment(Order $order, PaymongoService $paymongo)
    {
        if ($order->status !== 'pending' || $order->payment_mode === 'cash') {
            return $this->backToOrders($order);
        }

        if ($order->payment_session_id) {
            try {
                $status = $paymongo->sessionStatus($order->payment_session_id);

                if ($status === 'open') {
                    // Close the payment page first, then look again in case the customer paid just before
                    $paymongo->expireSession($order->payment_session_id);
                    $status = $paymongo->sessionStatus($order->payment_session_id);
                }
            } catch (\Throwable $e) {
                report($e);
                return redirect()->route('orders.index')
                    ->with('error', "Could not reach PayMongo, so Order #{$order->id} was not cancelled. Please try again in a moment.");
            }

            if ($status === 'paid') {
                return $this->completePaidOrder($order);
            }

            if ($status !== 'expired') {
                return redirect()->route('orders.index')
                    ->with('error', "The payment for Order #{$order->id} is still being processed. Please check again in a moment.");
            }
        } elseif (auth()->user()->role !== 'admin') {
            return redirect()->route('orders.index')
                ->with('error', "Order #{$order->id} has no payment reference. An admin must check PayMongo and cancel it.");
        }

        if (!$order->transition(['pending'], 'cancelled', returnStock: true)) {
            return $this->backToOrders($order);
        }

        ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'Payment Cancelled',
            'details' => "Order #{$order->id} ({$order->payment_mode}) was not paid - ingredients returned to stock",
        ]);

        return redirect()->route('orders.index')
            ->with('success', "Order #{$order->id} was cancelled and its ingredients are back in stock.");
    }

    private function completePaidOrder(Order $order)
    {
        if ($order->transition(['pending'], 'completed')) {
            $this->logSale($order);
        }

        return $this->backToOrders($order);
    }

    private function backToOrders(Order $order)
    {
        return $order->status === 'completed'
            ? redirect()->route('orders.index')->with('success', "Order #{$order->id} is paid and completed.")
            : redirect()->route('orders.index')->with('error', "Order #{$order->id} is {$order->status}; nothing was changed.");
    }

    private function logSale(Order $order): void
    {
        ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'New Order',
            'details' => "Order #{$order->id} (" . ucfirst($order->payment_mode) . ") - Total: {$order->total_price}",
        ]);
    }

    public function downloadReceipt(Order $order)
    {
        $order->load(['items.product', 'user']);
        $pdf = Pdf::loadView('orders.receipt', compact('order'));
        return $pdf->stream('receipt-'.$order->id.'.pdf');
    }

    public function requestVoid(Order $order)
    {
        if ($order->status !== 'completed') {
            return redirect()->back()->with('error', 'Only completed orders can be requested for void.');
        }

        $order->update(['status' => 'void_pending']);
        $employeeName = auth()->user()->name;

        ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'Void Requested',
            'details' => "Void requested for Order #{$order->id} by {$employeeName}"
        ]);

        return redirect()->back()->with('success', 'Void request submitted for Admin approval.');
    }

    public function voidOrder(Order $order)
    {
        // Unpaid online orders are cancelled instead, which also closes the payment page
        if (!$order->transition(['completed', 'void_pending'], 'voided', returnStock: true)) {
            return redirect()->back()->with('error', "Order #{$order->id} is {$order->status} and cannot be voided.");
        }

        ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'Void Order',
            'details' => "Voided Order #{$order->id}"
        ]);

        return redirect()->back()->with('success', "Order #{$order->id} has been voided and inventory restored.");
    }
}
