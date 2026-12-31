{{-- The plugins that are on (App\Models\JsPlugin): each in a tag of its own, so one with an error does not stop the next. --}}
@foreach (\App\Models\JsPlugin::forThisPage() as $plugin)
    <script src="{{ $plugin->url() }}" defer data-wk-plugin="{{ $plugin->name }}"></script>
@endforeach
