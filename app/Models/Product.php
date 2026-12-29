<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Carbon\Carbon;

class Product extends Model
{
    protected $fillable = [
        'category_id', 
        'parent_id', 
        'conversion_factor', 
        'name', 
        'sku', 
        'is_weighed', 
        'cost_price', 
        'selling_price', 
        'stock_level', 
        'low_stock_threshold',
        'supplier_id',
        'delivery_date',
        'wholesale_price',
        'wholesale_qty',
        'hide_from_alerts',
        'is_active'
    ];

    /**
     * Get the Wholesale Parent Sack belonging to this retail item.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'parent_id');
    }

    /**
     * Get any child retail items packed out of this wholesale sack.
     */
    public function children(): HasMany
    {
        return $this->hasMany(Product::class, 'parent_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function priceHistories(): HasMany
    {
        return $this->hasMany(ProductPriceHistory::class, 'product_id')->latest();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }
    
    public function batches()
    {
        // Filter out rows created by audit corrections (where num_boxes is null)
        return $this->hasMany(ProductBatch::class)->whereNotNull('num_boxes');
    }

    public function stockAdjustments()
    {
        // Separate relationship for audit logs if needed
        return $this->hasMany(ProductBatch::class)->whereNull('num_boxes');
    }

    /**
     * Resolves the effective cost, retail, and wholesale pricing of this product
     * for a specific target date (YYYY-MM-DD or datetime string).
     */
    public function getPricingForDate(?string $targetDate = null): array
    {
        $dateOnly = !empty($targetDate)
            ? Carbon::parse($targetDate)->toDateString()
            : now()->toDateString();

        // 1. Look for the latest batch delivered ON or BEFORE the target date
        $batch = ProductBatch::where('product_id', $this->id)
            ->whereNotNull('num_boxes')
            ->whereDate('delivery_date', '<=', $dateOnly)
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->first();

        // 2. Fallback: If the sale is older than the first recorded batch, grab the earliest batch
        if (!$batch) {
            $batch = ProductBatch::where('product_id', $this->id)
                ->whereNotNull('num_boxes')
                ->orderBy('delivery_date', 'asc')
                ->orderBy('id', 'asc')
                ->first();
        }

        // 3. Special Handling for Retail Rice (KILO-*) that inherits pricing from a parent sack
        if (!$batch && $this->parent_id) {
            $parentBatch = ProductBatch::where('product_id', $this->parent_id)
                ->whereNotNull('num_boxes')
                ->whereDate('delivery_date', '<=', $dateOnly)
                ->orderByDesc('delivery_date')
                ->orderByDesc('id')
                ->first();

            if (!$parentBatch) {
                $parentBatch = ProductBatch::where('product_id', $this->parent_id)
                    ->whereNotNull('num_boxes')
                    ->orderBy('delivery_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->first();
            }

            $priceHistory = ProductPriceHistory::where('product_id', $this->id)
                ->whereDate('created_at', '<=', $dateOnly)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            $historicalKiloSelling = $priceHistory
                ? (float)$priceHistory->new_selling_price
                : (float)$this->selling_price;

            if ($parentBatch) {
                $divisor = (float)($this->parent->conversion_factor ?? 50.00);
                if ($divisor <= 0) $divisor = 50.00;
                $parentCost = (float)$parentBatch->cost_price;

                return [
                    'cost_price'      => ($parentCost > 500) ? ($parentCost / $divisor) : $parentCost,
                    'selling_price'   => $historicalKiloSelling,
                    'wholesale_price' => null,
                ];
            }
        }

        if ($batch) {
            return [
                'cost_price'      => (float)$batch->cost_price,
                'selling_price'   => (float)$batch->selling_price,
                'wholesale_price' => $batch->wholesale_price ? (float)$batch->wholesale_price : null,
            ];
        }

        // 4. Default fallback to current product record
        return [
            'cost_price'      => (float)$this->cost_price,
            'selling_price'   => (float)$this->selling_price,
            'wholesale_price' => $this->wholesale_price ? (float)$this->wholesale_price : null,
        ];
    }
}