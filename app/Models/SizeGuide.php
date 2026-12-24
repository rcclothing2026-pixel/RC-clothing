<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reusable sizing table the admin creates and assigns to products. Content is
 * purified HTML shown in a modal on the product page.
 */
class SizeGuide extends Model
{
    protected $fillable = ['name', 'content', 'chart', 'image_path', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'chart' => 'array'];
    }

    /** Rows of either chart form: {type, rows} or a bare list (see readChart() in size-advisor-core.js). */
    public function chartRows(): array
    {
        $rows = is_array($this->chart) ? ($this->chart['rows'] ?? $this->chart) : [];

        return array_values(array_filter(is_array($rows) ? $rows : [], fn ($row) => is_array($row) && is_scalar($row['size'] ?? null)));
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
