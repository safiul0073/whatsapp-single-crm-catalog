<?php

namespace App\Modules\Manufacturing\Models;

use App\Modules\Media\Models\Media as LibraryMedia;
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
            'profile' => 'array',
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

    public const PROFILE_TEXT_FIELDS = ['name', 'tagline', 'about', 'location', 'established_year', 'workers', 'monthly_capacity', 'area_sqft', 'lead_time'];

    public const PROFILE_LIST_FIELDS = ['certifications', 'machines', 'capabilities', 'clients'];

    /**
     * The public factory profile, every key present, with the cover image resolved to a URL.
     *
     * @return array<string, mixed>
     */
    public function resolvedProfile(): array
    {
        $profile = is_array($this->profile) ? $this->profile : [];
        $resolved = [];
        foreach (self::PROFILE_TEXT_FIELDS as $key) {
            $value = $profile[$key] ?? null;
            $resolved[$key] = is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
        }
        foreach (self::PROFILE_LIST_FIELDS as $key) {
            $resolved[$key] = array_values(array_filter(array_map('strval', (array) ($profile[$key] ?? [])), fn (string $value): bool => trim($value) !== ''));
        }
        $resolved['highlights'] = array_values(array_filter(array_map(
            fn ($row): array => ['title' => trim((string) ($row['title'] ?? '')), 'text' => trim((string) ($row['text'] ?? ''))],
            (array) ($profile['highlights'] ?? []),
        ), fn (array $row): bool => $row['title'] !== ''));
        $resolved['cover_media_id'] = isset($profile['cover_media_id']) ? (int) $profile['cover_media_id'] : null;
        $cover = $resolved['cover_media_id'] ? LibraryMedia::query()->find($resolved['cover_media_id']) : null;
        $resolved['cover_url'] = $cover?->isImage() ? $cover->variantUrl('large') : null;

        return $resolved;
    }

    public function hasProfile(): bool
    {
        $profile = $this->resolvedProfile();

        return $profile['about'] !== null || $profile['name'] !== null;
    }
}
