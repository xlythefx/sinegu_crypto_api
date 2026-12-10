<?php

namespace App\Models;

use App\Services\Engine\WebhookPaths;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Asset extends Model
{
    protected $table = 'assets';

    protected $primaryKey = 'asset_id';

    protected $fillable = [
        'ticker',
        'type',
        'broker',
        'side',
        'asset_image',
        'max_increments',
        'base_size',
        // Leverage the engine asks for on entries; NULL = the alert's (25x by default).
        'leverage',
        'streak_sizing_enabled',
        'kill_switch_losses',
        'enabled',
        // Signal feeds that may open trades on the coin; NULL = every feed (feedsFor()).
        'feeds',
    ];

    protected function casts(): array
    {
        return [
            'max_increments' => 'float',
            'base_size' => 'float',
            'leverage' => 'integer',
            'streak_sizing_enabled' => 'boolean',
            'kill_switch_losses' => 'integer',
            'kill_switch_armed_at' => 'datetime',
            'killed_at' => 'datetime',
            'enabled' => 'boolean',
            // A size change waiting for the open position to close (PendingSizing).
            'pending_sizing' => 'array',
            'pending_since' => 'datetime',
            'feeds' => 'array',
        ];
    }

    /**
     * "Who trades it" (2026-12-10): the signal feeds that may OPEN trades on
     * this coin, in WebhookPaths::FEEDS order, or null = every feed. Exits
     * never ask — an open position always closes.
     *
     * The one normaliser for anything stored or compared: unknown names
     * dropped, duplicates folded, and a list naming every feed is null, so
     * "everyone" has one spelling.
     *
     * @return list<string>|null
     */
    public static function normalizeFeeds(?array $feeds): ?array
    {
        if ($feeds === null) {
            return null;
        }
        $kept = array_values(array_filter(
            WebhookPaths::FEEDS,
            fn (string $feed) => in_array($feed, array_map(fn ($f) => strtolower(trim((string) $f)), $feeds), true),
        ));

        return count($kept) === count(WebhookPaths::FEEDS) ? null : $kept;
    }

    /** May an account on `$feed` open a trade on this coin? */
    public function tradesFor(string $feed): bool
    {
        $feeds = self::normalizeFeeds($this->feeds);

        return $feeds === null || in_array($feed, $feeds, true);
    }

    /**
     * The kill switch's two lifecycle rules, wherever the write comes from
     * (asset form, card toggle, the Streak Sizing Settings tab):
     * - configuring or changing it re-arms it: only master losses from now on
     *   count, never the run that was already on the books;
     * - turning the coin back ON clears a trip and re-arms it, so the losing
     *   run that switched it off cannot switch it off again on the next sync.
     * A trip itself (App\Services\Assets\KillSwitch::trip) is a direct query
     * update and never passes through here.
     */
    protected static function booted(): void
    {
        static::saving(function (Asset $asset) {
            if ($asset->isDirty('kill_switch_losses')) {
                $asset->kill_switch_armed_at = now();
            }
            if ($asset->exists && $asset->isDirty('enabled') && $asset->enabled) {
                $asset->killed_at = null;
                $asset->killed_reason = null;
                $asset->kill_switch_armed_at = now();
            }
        });
    }

    /** Switched off by the kill switch and not turned back on yet. */
    public function isKilled(): bool
    {
        return ! $this->enabled && $this->killed_at !== null;
    }

    /** The streak ladder — loss and win steps (App\Services\Assets\StreakSizing). */
    public function streakSizes(): HasMany
    {
        return $this->hasMany(AssetStreakSize::class, 'asset_id', 'asset_id')->orderBy('kind')->orderBy('streak');
    }

    /**
     * A stored value that is NOT a file on this API's public disk: an absolute
     * URL, a data: URI, or a site path ("/litecoin-logo.jpg") served by the SPA
     * from its own `public/` folder — the coin logos shipped with the frontend.
     * Such values pass through as-is and are never deleted from storage.
     */
    public const EXTERNAL_IMAGE = '#^(https?://|data:|/)#i';

    /**
     * Serialize asset_image as a URL the browser can load. Stored values are
     * relative paths on the public disk (an uploaded image); EXTERNAL_IMAGE
     * values and NULL pass through unchanged. Use getRawOriginal('asset_image')
     * for the stored path (e.g. when deleting the old file).
     */
    protected function assetImage(): Attribute
    {
        return Attribute::make(
            get: function (?string $value) {
                if (! $value) {
                    return null;
                }
                if (preg_match(self::EXTERNAL_IMAGE, $value)) {
                    return $value;
                }

                return url(Storage::url($value));
            },
        );
    }
}
