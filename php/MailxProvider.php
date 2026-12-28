<?php

declare(strict_types=1);

namespace Mailx;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class MailxProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        $this->loadExtensionViews();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-mail::settings.$key");
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('minute', 'minute', 20, ['integer', 'between:1,300'])->field('number')->label($say('minute'))->help($say('minute_help')),
            Setting::make('hour', 'hour', 300, ['integer', 'between:1,20000'])->field('number')->label($say('hour'))->help($say('hour_help')),
            Setting::make('days', 'days', 30, ['integer', 'between:1,365'])->field('number')->label($say('days'))->help($say('days_help')),
        ]));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
            $this->registerWebRoutes($this->extensionPath('routes', 'web.php'));
        }

        // The panel writes its letter first. These only listen, and none of them can stop one.
        Event::listen(NotificationSending::class, static function (NotificationSending $event): void {
            rescue(fn () => Post::notifying($event));
        });
        Event::listen(MessageSending::class, static function (MessageSending $event): void {
            rescue(fn () => Post::sending($event));
        });
        Event::listen(MessageSent::class, static function (MessageSent $event): void {
            rescue(fn () => Post::sent($event));
        });
        Event::listen(NotificationFailed::class, static function (NotificationFailed $event): void {
            rescue(fn () => Post::failed($event));
        });
        Event::listen(JobExceptionOccurred::class, static function (JobExceptionOccurred $event): void {
            rescue(fn () => Post::broke($event));
        });
        $this->app->terminating(static fn () => rescue(fn () => Post::over()));

        $this->listenToServerOperations(static function (OperationCompleted $event): void {
            Tell::about($event);
        });
        $this->registerSchedule(function (Schedule $schedule): void {
            // Only when there is something: a panel that sends no letters to many runs nothing.
            $schedule->call(Clock::minute(...))->everyMinute()->name('mail:minute')->withoutOverlapping(5)->when(Clock::waits(...));
            $schedule->call(Clock::tidy(...))->dailyAt('04:40')->name('mail:tidy');
        });
        User::deleted(static function (User $user): void {
            rescue(function () use ($user): void {
                DB::table('mailx_off')->where('user_id', $user->id)->delete();
                DB::table('mailx_sent')->where('user_id', $user->id)->delete();
                DB::table('mailx_to')->where('user_id', $user->id)->where('state', 'waiting')->update(['state' => 'left', 'reason' => 'gone']);
            }, report: false);
        });
        // The panel deletes our files before it says "removed": what clears up must need none of our classes.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier !== 'mail') {
                return;
            }
            foreach (['off', 'sent', 'to', 'sendings', 'pictures', 'kept', 'letters', 'kinds'] as $table) {
                Schema::dropIfExists("mailx_$table");
            }
            DB::table('migrations')->where('migration', '2026_12_28_060000_create_mailx_tables')->delete();
        });
    }
}
