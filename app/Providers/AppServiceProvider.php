<?php

namespace App\Providers;

use AlizHarb\ActivityLog\Support\AuditSchema;
use App\Events\NotificationsUpdated;
use App\Filament\Shared\Users\ImpersonateUserAction;
use App\Http\Controllers\LogoutController;
use App\Http\Middleware\TrackPerformance;
use App\Mail\Transport\GraphMimeTransport;
use App\Models\CalendarEvent;
use App\Models\Matter;
use App\Models\PushSubscription;
use App\Models\Setting;
use App\Models\User;
use App\Services\MMS\Calendar\UnmatchedEventReferences;
use App\Services\MMS\MatterHistory;
use App\Services\Notifications\NotificationPreferences;
use App\Services\Push\WebPushSender;
use App\Support\CachedAuditSchema;
use App\Support\Currency;
use App\Support\Database\MariaDbGrammar;
use App\Support\Database\MySqlGrammar;
use App\Support\Database\SQLiteGrammar;
use App\Support\Dates;
use App\Support\Integrations;
use App\Support\InterfaceFont;
use App\Support\MobileDevice;
use App\Support\ModelLabels;
use App\Support\ThemeManager;
use App\Support\TranslationLoader;
use Carbon\Carbon;
use Carbon\Translator as CarbonTranslator;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Auth\Http\Controllers\LogoutController as FilamentLogoutController;
use Filament\Forms\Components\Field;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Assets\Css;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\FileLoader;
use Spatie\Activitylog\Actions\LogActivityAction;
use Throwable;
use TomatoPHP\FilamentUsers\Filament\Resources\Users\Tables\UserActions;

class AppServiceProvider extends ServiceProvider
{
    private static bool $historyHooked = false;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance for the request: its terminate() reads what its
        // handle() counted (Laravel otherwise makes a new one for each).
        $this->app->singleton(TrackPerformance::class);

        // Who is told of what, read once for the request or the job.
        $this->app->scoped(NotificationPreferences::class);
        // The theme of the page: found once per request (App\Support\ThemeManager).
        $this->app->scoped(ThemeManager::class);
        // Sign out: of this device only — "remember me" kept on the others (App\Http\Controllers\LogoutController).
        $this->app->bind(FilamentLogoutController::class, LogoutController::class);
        // A key that is a whole sentence (a label translated and handed to __() again) names no file (App\Support\TranslationLoader).
        $this->app->extend('translation.loader', fn (FileLoader $loader): FileLoader => TranslationLoader::from($loader));

        // Arabic searched as it is meant: أحمد and احمد, علي and على, مهرة and مهره found alike (App\Support\ArabicSearch).
        foreach ([
            'mysql' => [MySqlConnection::class, MySqlGrammar::class],
            'mariadb' => [MariaDbConnection::class, MariaDbGrammar::class],
            'sqlite' => [SQLiteConnection::class, SQLiteGrammar::class],
        ] as $driver => [$connection, $grammar]) {
            Connection::resolverFor($driver, function ($pdo, string $database, string $prefix, array $config) use ($connection, $grammar): Connection {
                $db = new $connection($pdo, $database, $prefix, $config);
                $db->setQueryGrammar(new $grammar($db));

                return $db;
            });
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // This office's own Microsoft 365, Pusher, cron link and WhatsApp
        // (System Settings → Integrations), over .env — first, before
        // anything sends, broadcasts or queues.
        Integrations::apply();

        // A Microsoft 365 mailbox's emails sent whole, their Message-ID kept: the replies to them known as replies.
        Mail::extend('microsoft-graph', fn (): GraphMimeTransport => new GraphMimeTransport(
            (string) config('mail.from.address'),
            $this->app->make('mail.microsoft-graph.token-provider'),
        ));

        // Dates and times shown as set for the whole system (Settings → General): tables, pages, date pickers.
        Dates::configureFilament();

        // The activity log's column checks, read once a day, not five
        // queries a request (bound here: the package binds its own when
        // registered, after this provider's register()).
        $this->app->singleton(AuditSchema::class, CachedAuditSchema::class);

        // Each activity knows the matter it is about: the matter's History tab (MatterHistory). Not while an
        // update has its code but not yet the column. Once a process (the callbacks are kept statically).
        if (! self::$historyHooked) {
            self::$historyHooked = true;
            LogActivityAction::beforeLogging(function (Model $activity): void {
                static $column;
                $column ??= Schema::hasColumn($activity->getTable(), 'matter_id');

                if ($column && $activity->getAttribute('matter_id') === null) {
                    $activity->setAttribute('matter_id', MatterHistory::matterIdOf($activity->subject));
                }
            });
        }

        // The language switcher's middleware calls App::setLocale() on every
        // request, which only changes __()/trans() — it never touches Carbon's
        // OWN locale. Filament's ->date()/->dateTime() column helpers format
        // through Carbon::translatedFormat(), which reads Carbon's locale, not
        // the app's, so every date across the panel kept rendering with
        // English month names ("Sep") under an otherwise fully Arabic UI.
        // App::setLocale() dispatches this event on every call, so listening
        // here keeps the two in sync without depending on which middleware or
        // code path changed the locale.
        Event::listen(
            LocaleUpdated::class,
            fn (LocaleUpdated $event) => Carbon::setLocale($event->locale),
        );

        // Arabic day names in full everywhere a short one is asked for
        // ('D' / 'ddd'): «الثلاثاء», not Carbon's «ثلاثاء». Set on both of
        // Carbon's translators: the global one (used after the app switches
        // to Arabic) and the per-locale one (a date's own ->locale('ar')).
        $fullArabicDays = ['weekdays_short' => ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت']];
        Carbon::getTranslator()->setMessages('ar', $fullArabicDays);
        CarbonTranslator::get('ar')->setMessages('ar', $fullArabicDays);

        // "Events naming a matter that is not in the system" is kept for ten
        // minutes; any change to an event or a matter starts it afresh.
        foreach ([CalendarEvent::class, Matter::class] as $model) {
            $model::saved(fn () => UnmatchedEventReferences::forget());
            $model::deleted(fn () => UnmatchedEventReferences::forget());
        }

        Setting::applyMailConfig();

        // A sound for each new notification and chat message, with its
        // on/off button beside the notifications bell.
        FilamentView::registerRenderHook(
            PanelsRenderHook::USER_MENU_BEFORE,
            fn (): string => auth()->check() ? view('filament.partials.notification-sound')->render() : '',
        );

        // TinyMCE (App\Filament\Forms\Components\RichText) is self-hosted
        // and loaded only on a page with an editor (resources/js/rich-text-field.js).
        // The package it comes with would put TinyMCE from a CDN, its own
        // editor script and its styles on every page: they are taken off.
        self::withoutTinyEditorAssets();
        self::withTourStylesFollowingTheTheme();

        // The font that draws the Dirham sign, on every panel page.
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): string => (string) Currency::fontLink());

        // A select's options filtered in the browser: Arabic searched as it is meant there too (App\Support\ArabicSearch).
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.partials.arabic-search-script')->render());

        // Every page opens at its top — the browser otherwise put a reloaded
        // page, or one returned to, back where it was scrolled. A link to a
        // place on a page (#…) still goes there.
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => '<script>if ("scrollRestoration" in history) { history.scrollRestoration = "manual"; }'
                .' window.addEventListener("load", () => { if (! location.hash) { window.scrollTo(0, 0); } });</script>',
        );

        // The system's font, when an uploaded one (Calibri …) is chosen for it.
        // Signed in only: the font's file is served to signed-in users alone,
        // and its address asked for from the login page became "the page you
        // wanted" — after signing in the browser was sent to the font file
        // and offered to download it.
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): string => auth()->check() ? InterfaceFont::css() : '');

        // The theme's corners, spacing and sidebar (its colours: App\Http\Middleware\ApplyTheme).
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): string => app(ThemeManager::class)->css());

        // On a phone, typing in a field smaller than 16px makes the iPhone
        // zoom the whole page in (and leave it zoomed): the chat box, the
        // search, every form field. 16px there, as they are elsewhere.
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => '<style>@media (max-width: 767px) { input:not([type=checkbox]):not([type=radio]):not([type=range]), textarea, select, [contenteditable=true] { font-size: 16px !important; } }</style>',
        );

        // A page left open past the session's lifetime (a laptop asleep
        // overnight): its next click or poll comes back 419, and Livewire
        // asked "This page has expired" — cancel it and every click failed,
        // which looked like being signed out. Reload instead: "remember me"
        // signs the user straight back in; without it, the login page.
        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => '<script>(() => { const expired = () => Livewire.interceptRequest(({ onError }) => onError(({ response, preventDefault }) => {'
                .' if (response.status === 419) { preventDefault(); if (! window.wakeelReloading) { window.wakeelReloading = true; window.location.reload(); } }'
                .' })); window.Livewire ? expired() : document.addEventListener("livewire:init", expired); })();</script>',
        );

        // Action labels translated as they are shown. A notification keeps
        // its buttons' labels as sent, so a "View" showed in English to an
        // Arabic reader; the senders keep the key (translateLabel(false)
        // when sending) and each reader sees it in their own language. A
        // label already translated has no key and stays as it is.
        Action::configureUsing(fn (Action $action) => $action->translateLabel());

        // The same for a table's columns and filters, an entry on a page and a form's field: one left to name
        // itself from its attribute ("name", "is_active") showed "Name", "Is active" in English. A label
        // already translated has no key and stays as it is.
        // (A column or filter: its name made a label as Filament makes it, then translated — not translateLabel(),
        // which would hand a label given as HTML to __() too.)
        Column::configureUsing(fn (Column $column) => $column->label(fn (Column $column): string => __((string) str($column->getName())
            ->beforeLast('.')->afterLast('.')->kebab()->replace(['-', '_'], ' ')->ucfirst())));
        BaseFilter::configureUsing(fn (BaseFilter $filter) => $filter->label(fn (BaseFilter $filter): string => __((string) str($filter->getName())
            ->before('.')->kebab()->replace(['-', '_'], ' ')->ucfirst())));
        // A table's secondary column (a level, a fee, a date …): hidden by default on a phone, where the table is
        // narrow, shown elsewhere — and on either, in the table's column menu to be turned on or off.
        Column::macro('toggledHiddenOnPhone', function (): Column {
            /** @var Column $this */
            return $this->toggleable(isToggledHiddenByDefault: fn (): bool => MobileDevice::is());
        });
        Entry::configureUsing(fn (Entry $entry) => $entry->translateLabel());
        Field::configureUsing(fn (Field $field) => $field->translateLabel());

        // Roomier dialogs: a form opens wide, a confirmation a little wider
        // than Filament's own. One that sets its own width keeps it.
        Action::configureUsing(fn (Action $action) => $action
            ->modalWidth(fn (Action $action): Width => $action->isConfirmationRequired() ? Width::Large : Width::SixExtraLarge));

        // An action outside a table (a page's Export, Import, Create …)
        // named its records by adding "s" to the singular — "تصدير
        // القضيةs" — Filament having no plural for them. Their model's
        // plural instead (ModelLabels); in a table, the table's, as before.
        Action::configureUsing(fn (Action $action) => $action
            ->pluralModelLabel(fn (Action $action): ?string => $action->getTable() ? null : ModelLabels::plural($action->getModel())));

        // Every table named in the reader's language, singular and plural,
        // unless it names itself (a resource's own tables do): reports and
        // widgets showed "matters", or "القضيةs", in their filter and column
        // modals.
        Table::configureUsing(fn (Table $table) => $table
            ->modelLabel(fn (Table $table): ?string => ModelLabels::singular($table->getModel()))
            ->pluralModelLabel(fn (Table $table): ?string => ModelLabels::plural($table->getModel())));

        // The first page after signing in introduces the User Guide (a
        // cookie remembers, per user, once it was opened or skipped). Not
        // on the guide itself.
        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => auth()->check()
                && session()->pull('wakeel.prompt_user_guide', false)
                && ! request()->routeIs('filament.*.pages.user-guide')
                    ? view('filament.partials.user-guide-intro')->render()
                    : '',
        );

        // A notification (in the bell, or a toast) opens what it is about
        // when clicked anywhere — not only on its small "View" button.
        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => '<script>document.addEventListener("click", (event) => {'
                .' const notification = event.target.closest(".fi-no-notification");'
                .' if (! notification || event.target.closest("a, button, input, [role=button]")) { return; }'
                .' notification.querySelector(".fi-no-notification-actions a[href]")?.click();'
                .' });</script>',
        );

        // N or Ctrl+Alt+N: the page's Create (each Create action is marked
        // for it; the matters dashboard adds its own "new matter").
        CreateAction::configureUsing(fn (CreateAction $action) => $action->extraAttributes(['data-shortcut-create' => 'true'], merge: true));
        FilamentView::registerRenderHook(PanelsRenderHook::BODY_END, fn (): string => view('filament.partials.create-shortcut')->render());

        // ->aed(): an amount with the Dirham sign before it, in table columns,
        // detail entries and table totals (instead of money('AED')).
        foreach ([TextColumn::class, TextEntry::class, Summarizer::class] as $component) {
            $component::macro('aed', function (int $decimals = 2) {
                /** @var TextColumn|TextEntry|Summarizer $this */
                return $this
                    ->formatStateUsing(fn ($state) => is_numeric($state) ? Currency::format($state, $decimals) : $state)
                    ->html();
            });
        }

        // Our Impersonate button on the users table, in place of the
        // package's (config/filament-users.php explains why).
        UserActions::register(ImpersonateUserAction::make());

        // Every database notification — a Laravel Notification or Filament's
        // sendToDatabase() — pings the user's open tabs over Pusher, so the
        // bell and toasts show it at once rather than on the next poll. Once
        // per user per request (named defer), after the response, and never
        // allowed to break whatever sent the notification.
        // After every login, the first page offers desktop notifications
        // again if this browser does not have them on.
        Event::listen(Login::class, function (): void {
            if (app()->bound('session')) {
                session()->put('wakeel.prompt_desktop_notifications', true);
                // And introduces the User Guide, until it is opened or skipped.
                session()->put('wakeel.prompt_user_guide', true);
            }
        });

        Event::listen(NotificationSent::class, function (NotificationSent $event) {
            if ($event->channel !== 'database' || ! $event->notifiable instanceof User) {
                return;
            }

            $userId = $event->notifiable->getKey();

            // And as a Web Push to every browser and phone the user allowed —
            // shown even with no Wakeel tab open.
            if ($event->response instanceof DatabaseNotification
                && PushSubscription::where('user_id', $userId)->exists()) {
                $payload = WebPushSender::payloadFor($event->response);

                defer(function () use ($userId, $payload) {
                    try {
                        app(WebPushSender::class)->sendToUser($userId, $payload);
                    } catch (Throwable $e) {
                        report($e);
                    }
                });
            }

            if (! in_array(config('broadcasting.default'), ['pusher', 'reverb'], true)) {
                return;
            }

            defer(function () use ($userId) {
                try {
                    broadcast(new NotificationsUpdated($userId));
                } catch (Throwable $e) {
                    report($e);
                }
            }, "notifications-updated-{$userId}");
        });
    }

    /**
     * The visualbuilder/filament-tinyeditor package's assets off every page:
     * TinyMCE from a CDN, the language packs from another, its editor script
     * and its styles. App\Filament\Forms\Components\RichText brings its own,
     * self-hosted, where an editor is.
     */
    private static function withoutTinyEditorAssets(): void
    {
        $package = 'visualbuilder/filament-tinyeditor';

        (function () use ($package): void {
            foreach (['scripts', 'styles', 'alpineComponents'] as $assets) {
                if (property_exists($this, $assets)) {
                    unset($this->{$assets}[$package]);
                }
            }
        })->call(FilamentAsset::getFacadeRoot());
    }

    /**
     * The jibaymcs/filament-tour package's styles, in the copy whose dark: rules follow Wakeel's dark mode, not
     * the computer's (resources/css/vendor/filament-tour.css): its own turned every dark:text-white field white
     * on white when Wakeel is light on a computer set to dark. In its place, under a name of its own: a browser
     * keeping the old file (its address carries only the package's version) fetches this one afresh.
     */
    private static function withTourStylesFollowingTheTheme(): void
    {
        $package = 'jibaymcs/filament-tour';
        $styles = Css::make('filament-tour-styles-themed', resource_path('css/vendor/filament-tour.css'))->package($package);

        (function () use ($package, $styles): void {
            if (isset($this->styles[$package])) {
                $this->styles[$package] = [$styles];
            }
        })->call(FilamentAsset::getFacadeRoot());
    }
}
