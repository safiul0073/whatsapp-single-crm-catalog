<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;

class ManufacturingSetting extends Model
{
    public const DEFAULT_OPTIONS = [
        'fabrics' => ['100% Cotton', 'Combed Cotton', 'Cotton Polyester (CVC)', 'Polyester', 'French Terry', 'Fleece', 'Pique', 'Denim'],
        'gsm' => [140, 160, 180, 200, 220, 240, 280, 320],
        'sizes' => ['XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL'],
        'customizations' => ['screen_print', 'dtf_print', 'sublimation', 'embroidery', 'woven_label', 'hang_tag', 'custom_packaging'],
    ];

    protected $table = 'mfg_settings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'options' => 'array',
            'default_margin_percent' => 'decimal:2',
        ];
    }

    public static function forWorkspace(int $workspaceId): self
    {
        $settings = static::query()->firstOrCreate(['workspace_id' => $workspaceId]);

        return $settings->wasRecentlyCreated ? $settings->refresh() : $settings;
    }

    /**
     * @return array{fabrics: list<string>, gsm: list<int>, sizes: list<string>, customizations: list<string>}
     */
    public function resolvedOptions(): array
    {
        $options = is_array($this->options) ? $this->options : [];

        return [
            'fabrics' => array_values(array_filter((array) ($options['fabrics'] ?? self::DEFAULT_OPTIONS['fabrics']))),
            'gsm' => array_values(array_map('intval', (array) ($options['gsm'] ?? self::DEFAULT_OPTIONS['gsm']))),
            'sizes' => array_values(array_filter((array) ($options['sizes'] ?? self::DEFAULT_OPTIONS['sizes']))),
            'customizations' => array_values(array_intersect((array) ($options['customizations'] ?? self::DEFAULT_OPTIONS['customizations']), self::DEFAULT_OPTIONS['customizations'])),
        ];
    }
}
