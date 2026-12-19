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

    public const PROFILE_TEXT_FIELDS = ['name', 'tagline', 'about', 'location', 'established_year', 'workers', 'monthly_capacity', 'area_sqft', 'lead_time',
        'business_type', 'production_lines', 'sample_time', 'payment_terms', 'shipping_terms', 'address', 'contact_person', 'phone', 'email', 'working_hours'];

    public const PROFILE_LIST_FIELDS = ['certifications', 'machines', 'capabilities', 'clients', 'export_markets', 'sustainability'];

    /** Lists of title and text rows: selling points, quality process, company timeline (year and event), questions and answers. */
    public const PROFILE_PAIR_FIELDS = ['highlights', 'quality_steps', 'milestones', 'faqs'];

    /** How many people (owner, CEO, managing director) the profile can introduce. */
    public const MAX_LEADERS = 3;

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
        foreach (self::PROFILE_PAIR_FIELDS as $key) {
            $resolved[$key] = array_values(array_filter(array_map(
                fn ($row): array => ['title' => trim((string) ($row['title'] ?? '')), 'text' => trim((string) ($row['text'] ?? ''))],
                (array) ($profile[$key] ?? []),
            ), fn (array $row): bool => $row['title'] !== ''));
        }
        $resolved['leaders'] = $this->resolvedLeaders((array) ($profile['leaders'] ?? []));
        $resolved['cover_media_id'] = isset($profile['cover_media_id']) ? (int) $profile['cover_media_id'] : null;
        $cover = $resolved['cover_media_id'] ? LibraryMedia::query()->find($resolved['cover_media_id']) : null;
        $resolved['cover_url'] = $cover?->isImage() ? $cover->variantUrl('large') : null;

        return $resolved;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{media_id: ?int, photo_url: ?string, name: string, role: ?string, message: ?string}>
     */
    private function resolvedLeaders(array $rows): array
    {
        $rows = array_values(array_filter($rows, fn (mixed $row): bool => is_array($row) && trim((string) ($row['name'] ?? '')) !== ''));
        $mediaIds = array_filter(array_column($rows, 'media_id'));
        $photos = $mediaIds === [] ? collect() : LibraryMedia::query()->whereIn('id', $mediaIds)->get()->keyBy('id');

        return array_map(function (array $row) use ($photos): array {
            $photo = $photos->get((int) ($row['media_id'] ?? 0));

            return [
                'media_id' => $photo?->id,
                'photo_url' => $photo?->isImage() ? $photo->variantUrl('large') : null,
                'name' => trim((string) $row['name']),
                'role' => trim((string) ($row['role'] ?? '')) ?: null,
                'message' => trim((string) ($row['message'] ?? '')) ?: null,
            ];
        }, $rows);
    }

    public function hasProfile(): bool
    {
        $profile = $this->resolvedProfile();

        return $profile['about'] !== null || $profile['name'] !== null;
    }
}
