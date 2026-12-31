<?php

namespace App\Http\Controllers;

use App\Models\JsPlugin;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A plugin's file, for the pages of signed-in users, while it is on. */
class JsPluginFileController extends Controller
{
    public function __invoke(JsPlugin $plugin, string $version): StreamedResponse
    {
        // Not signed in: refused, never sent to the login (see routes/web.php).
        abort_unless(auth()->check(), 403);
        abort_unless($plugin->is_enabled && Storage::disk(JsPlugin::DISK)->exists($plugin->file), 404);

        return Storage::disk(JsPlugin::DISK)->response($plugin->file, 'plugin.js', [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            // The address changes with the file: cached for long.
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }
}
