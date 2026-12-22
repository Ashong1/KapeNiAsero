<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Talks to PayMongo's Checkout Sessions API. Every method throws when PayMongo
 * cannot be reached or refuses the request.
 */
class PaymongoService
{
    /**
     * @return array{id: string, checkout_url: string}
     */
    public function createSession(Order $order): array
    {
        $data = $this->client()->post('/checkout_sessions', [
            'data' => [
                'attributes' => [
                    'billing' => [
                        'name' => $order->user->name,
                        'email' => $order->user->email,
                    ],
                    'line_items' => [[
                        'currency' => 'PHP',
                        'amount' => (int) round($order->total_price * 100), // centavos
                        'name' => 'Order #' . $order->id,
                        'quantity' => 1,
                    ]],
                    'payment_method_types' => ['gcash', 'card', 'paymaya'],
                    'success_url' => route('orders.success', $order),
                    'cancel_url' => route('orders.cancelPayment', $order),
                    'reference_number' => (string) $order->id,
                ],
            ],
        ])->throw()->json('data');

        if (empty($data['id']) || empty($data['attributes']['checkout_url'])) {
            throw new \RuntimeException('PayMongo returned no checkout page.');
        }

        return ['id' => $data['id'], 'checkout_url' => $data['attributes']['checkout_url']];
    }

    /**
     * @return string 'paid', 'processing', 'expired' or 'open'
     */
    public function sessionStatus(string $sessionId): string
    {
        $session = $this->client()->get("/checkout_sessions/{$sessionId}")->throw()->json('data.attributes');

        $payments = collect($session['payments'] ?? []);
        $intentStatus = $session['payment_intent']['attributes']['status'] ?? null;

        if ($intentStatus === 'succeeded' || $payments->contains(fn ($p) => ($p['attributes']['status'] ?? null) === 'paid')) {
            return 'paid';
        }

        if ($intentStatus === 'processing') {
            return 'processing';
        }

        return ($session['status'] ?? null) === 'expired' ? 'expired' : 'open';
    }

    /**
     * Close the payment page so the customer can no longer pay on it.
     */
    public function expireSession(string $sessionId): void
    {
        $this->client()->post("/checkout_sessions/{$sessionId}/expire")->throw();
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl('https://api.paymongo.com/v1')
            ->withBasicAuth((string) config('services.paymongo.secret_key'), '')
            ->acceptJson()
            ->asJson()
            ->timeout(15);
    }
}
