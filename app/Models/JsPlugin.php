<?php

namespace App\Models;

use App\Filament\Shared\Resources\JsPlugins\JsPluginResource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A JavaScript file run on every page of both panels while it is on, for everyone signed in. It can do whatever the
 * user looking at the page can, so only the super administrator adds one or turns it on (JsPluginPolicy), and the
 * activity log keeps who did. The file is private: read through JsPluginFileController.
 */
#[Fillable('name', 'file', 'file_name', 'is_enabled')]
class JsPlugin extends Model
{
    use LogsActivity;

    public const DISK = 'local';

    public const DIRECTORY = 'js-plugins';

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        // Replaced or deleted: the old file is not left on the server.
        static::updated(function (JsPlugin $plugin): void {
            if ($plugin->wasChanged('file') && filled($plugin->getOriginal('file'))) {
                Storage::disk(self::DISK)->delete($plugin->getOriginal('file'));
            }
        });
        static::deleted(fn (JsPlugin $plugin) => Storage::disk(self::DISK)->delete($plugin->file));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /**
     * Those to run on the page being drawn. None before signing in, so none is near a password there; and none on the
     * Plugins page itself: one that breaks the pages can always be turned off from it.
     *
     * @return Collection<int, self>
     */
    public static function forThisPage(): Collection
    {
        if (! auth()->check() || request()->routeIs(JsPluginResource::getRouteBaseName().'.*')) {
            return new Collection;
        }

        // On every page: it must never be what breaks one, as between an update's files and its migration.
        return rescue(fn () => self::query()->where('is_enabled', true)->orderBy('id')->get(), new Collection, report: false);
    }

    /** Its address, new with each file uploaded, so the browser may keep it. */
    public function url(): string
    {
        return route('js-plugins.file', ['plugin' => $this, 'version' => pathinfo($this->file, PATHINFO_FILENAME)]);
    }
}
