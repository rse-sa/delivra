<?php

namespace RSE\Delivra;

use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\ServiceProvider;
use RSE\Delivra\Digest\Channels\DigestChannel;
use RSE\Delivra\Digest\Console\SendCommand as DigestSendCommand;
use RSE\Delivra\Digest\DigestManager;
use RSE\Delivra\Fcm\Channels\FcmChannel;
use RSE\Delivra\Fcm\Console\TestCommand as FcmTestCommand;
use RSE\Delivra\Fcm\FcmManager;
use RSE\Delivra\InApp\Channels\InAppChannel;
use RSE\Delivra\InApp\InAppManager;
use RSE\Delivra\Sms\Channels\SmsChannel;
use RSE\Delivra\Sms\Sms;
use RSE\Delivra\Telegram\Channels\TelegramChannel;
use RSE\Delivra\Telegram\Console\PollCommand as TelegramPollCommand;
use RSE\Delivra\Telegram\Console\WebhookCommand as TelegramWebhookCommand;
use RSE\Delivra\Telegram\Telegram;
use RSE\Delivra\WebPush\Channels\WebPushChannel;
use RSE\Delivra\WebPush\Console\VapidCommand as WebPushVapidCommand;
use RSE\Delivra\WebPush\WebPushManager;
use RSE\Delivra\WhatsApp\Channels\WhatsAppChannel;
use RSE\Delivra\WhatsApp\Console\ListTemplatesCommand;
use RSE\Delivra\WhatsApp\Console\MakeTemplateCommand;
use RSE\Delivra\WhatsApp\Webhook\WebhookHandler;
use RSE\Delivra\WhatsApp\WhatsAppManager;

class DelivraServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/delivra.php', 'delivra');

        $this->app->singleton('delivra-sms', function ($app) {
            return new Sms($app->make('config')->get('delivra.sms'));
        });

        $this->app->singleton('delivra-telegram', function ($app) {
            return new Telegram($app->make('config')->get('delivra.telegram'));
        });

        $this->app->singleton('delivra-whatsapp', function ($app) {
            return new WhatsAppManager($app->make('config')->get('delivra.whatsapp', []));
        });

        $this->app->alias('delivra-telegram', Telegram::class);

        $this->app->alias('delivra-whatsapp', WhatsAppManager::class);

        $this->app->singleton('delivra-fcm', function ($app) {
            return new FcmManager($app->make('config')->get('delivra.fcm', []));
        });

        $this->app->alias('delivra-fcm', FcmManager::class);

        $this->app->singleton('delivra-webpush', function ($app) {
            return new WebPushManager($app->make('config')->get('delivra.webpush', []));
        });

        $this->app->alias('delivra-webpush', WebPushManager::class);

        $this->app->singleton('delivra-in-app', function ($app) {
            return new InAppManager($app->make('config')->get('delivra.in_app', []));
        });

        $this->app->alias('delivra-in-app', InAppManager::class);

        $this->app->singleton('delivra-digest', function ($app) {
            // null in an app whose config was cached before this key existed
            return new DigestManager($app->make('config')->get('delivra.digest') ?? []);
        });

        $this->app->alias('delivra-digest', DigestManager::class);

        $this->app->bind(WebhookHandler::class, function ($app) {
            return new WebhookHandler(
                $app->make('delivra-whatsapp'),
                (int) $app->make('config')->get('delivra.whatsapp.webhook.deduplicate_for', 86400),
            );
        });
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'delivra');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'delivra');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../lang' => $this->app->langPath('vendor/delivra'),
            ], 'delivra-lang');

            $this->publishes([
                __DIR__ . '/../config/delivra.php' => config_path('delivra.php'),
            ], 'delivra-config');

            $this->publishes([
                __DIR__ . '/../stubs/whatsapp-template.stub' => base_path('stubs/whatsapp-template.stub'),
            ], 'delivra-stubs');

            $this->publishes([
                __DIR__ . '/../stubs/create_push_subscriptions_table.php.stub' => database_path('migrations/' . date('Y_m_d_His') . '_create_push_subscriptions_table.php'),
            ], 'delivra-webpush-migrations');

            $this->publishes([
                __DIR__ . '/../stubs/sw.js' => public_path('sw.js'),
            ], 'delivra-webpush-sw');

            $this->publishes([
                __DIR__ . '/../stubs/create_in_app_notifications_table.php.stub' => database_path('migrations/' . date('Y_m_d_His') . '_create_in_app_notifications_table.php'),
            ], 'delivra-in-app-migrations');

            $this->publishes([
                __DIR__ . '/../stubs/create_notification_digest_items_table.php.stub' => database_path('migrations/' . date('Y_m_d_His') . '_create_notification_digest_items_table.php'),
            ], 'delivra-digest-migrations');

            $this->publishes([
                __DIR__ . '/../resources/views/digest' => resource_path('views/vendor/delivra/digest'),
            ], 'delivra-digest-views');

            $this->commands([
                ListTemplatesCommand::class,
                MakeTemplateCommand::class,
                FcmTestCommand::class,
                WebPushVapidCommand::class,
                TelegramWebhookCommand::class,
                TelegramPollCommand::class,
                DigestSendCommand::class,
            ]);
        }

        if (config('delivra.whatsapp.webhook.enabled')) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/whatsapp.php');
        }

        if (config('delivra.telegram.webhook.enabled')) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/telegram.php');
        }

        if (config('delivra.in_app.routes.enabled')) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/in-app.php');
        }

        $this->app->afterResolving(ChannelManager::class, function (ChannelManager $manager) {
            $manager->extend('sms', function ($app) {
                return new SmsChannel($app->make('delivra-sms'));
            });

            $manager->extend('telegram', function ($app) {
                return new TelegramChannel($app->make('delivra-telegram'));
            });

            $manager->extend('whatsapp', function () {
                return new WhatsAppChannel;
            });

            if ($name = config('delivra.fcm.channel')) {
                $manager->extend($name, function () {
                    return new FcmChannel;
                });
            }

            if ($name = config('delivra.webpush.channel')) {
                $manager->extend($name, function () {
                    return new WebPushChannel;
                });
            }

            if ($name = config('delivra.in_app.channel')) {
                $manager->extend($name, function () {
                    return new InAppChannel;
                });
            }

            if ($name = config('delivra.digest.channel', 'digest')) {
                $manager->extend($name, function () {
                    return new DigestChannel;
                });
            }
        });
    }
}
