<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 
        'customer_name', // <--- ADD THIS
        'subtotal',
        'discount_name',
        'discount_amount',
        'total_price',
        'cash_tendered',
        'change_amount',
        'payment_mode', 
        'payment_session_id',
        'status', 
        'order_type'
    ];

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeCompleted(Builder $query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeVoided(Builder $query)
    {
        return $query->where('status', 'voided');
    }

    public function scopeDateRange(Builder $query, $start, $end)
    {
        return $query->whereBetween('created_at', [
            Carbon::parse($start)->startOfDay(), 
            Carbon::parse($end)->endOfDay()
        ]);
    }

    /**
     * Move the order to a new status, but only from one of the given statuses.
     * The row is locked, so two people clicking at once cannot both succeed.
     */
    public function transition(array $from, string $to, bool $returnStock = false): bool
    {
        return DB::transaction(function () use ($from, $to, $returnStock) {
            $current = self::lockForUpdate()->findOrFail($this->id);

            if (!in_array($current->status, $from, true)) {
                $this->setRawAttributes($current->getAttributes(), true);
                return false;
            }

            if ($returnStock) {
                $this->returnIngredientsToStock();
            }

            return $this->update(['status' => $to]);
        });
    }

    private function returnIngredientsToStock(): void
    {
        foreach ($this->items()->with('product.ingredients')->get() as $item) {
            foreach ($item->product?->ingredients ?? [] as $ingredient) {
                // Query by id: the same ingredient can appear in several items
                Ingredient::whereKey($ingredient->id)
                    ->increment('stock', $ingredient->pivot->quantity_needed * $item->quantity);
            }
        }
    }
}
