# MonkeysLegion Notifications

A multi-channel notification system for the MonkeysLegion framework. Deeply integrated with the MonkeysLegion Queue, Query, and Mail packages while maintaining strict modular isolation.

## 🚀 Overview

MonkeysLegion Notifications allows you to send messages across various delivery channels (Mail, Database, Slack, Teams, SMS, Push and webhooks) following a clean, expressive API. It supports asynchronous delivery out-of-the-box by leveraging the `MonkeysLegion-Queue` system.

## ✨ Features

- 📨 **Multi-Channel Delivery** - Mail, Database, Slack, Teams, [SMS](#-sms) (Twilio, Vonage), [Push](#-push) (FCM, APNs) and webhooks.
- ⚡ **Queue Integration** - Automatically background heavy notification dispatches (e.g., SMTP) using the `ShouldQueue` interface.
- 🎯 **Notifiable Entities** - Easy integration with your Models/Entities via the `Notifiable` trait.
- 🏷️ **Attribute Triggers** - Trigger notifications automatically using PHP 8 attributes on DTOs or Entity properties.
- 🛡️ **PSR Compliant** - Built with PSR-14 event dispatching and standard isolation principles.

## 📦 Installation

```bash
composer require monkeyscloud/monkeyslegion-notifications
```

## ⚙️ Setup

You can bootstrap notifications in two ways depending on how much automation you want.

### 1. Manual setup (full control)

Configure and wire all components yourself.

```php
use MonkeysLegion\Events\ListenerProvider;
use MonkeysLegion\Notifications\Attributes\AttributeProcessor;
use MonkeysLegion\Notifications\Channels\DatabaseChannel;
use MonkeysLegion\Notifications\Channels\MailChannel;
use MonkeysLegion\Notifications\NotificationListener;
use MonkeysLegion\Notifications\NotificationManager;

$manager = new NotificationManager(
    events: $eventDispatcher, // optional
    queue: $queueDispatcher   // optional
);

$manager->extend('mail', fn () => new MailChannel($mailer, $renderer));
$manager->extend('database', fn () => new DatabaseChannel($queryBuilder, 'notifications'));

$processor = new AttributeProcessor($manager);
$listenerProvider = new ListenerProvider();
$listener = new NotificationListener(
    manager: $manager,
    processor: $processor,
    dispatcher: $listenerProvider
);
```

Use this approach when you want explicit, per-service control over construction and registration.

### 2. Near-auto setup (ServiceProvider + MonkeysLegion-DI)

Use the package `NotificationServiceProvider` with the container from `monkeyscloud/monkeyslegion-di`.
The provider wires `NotificationManager`, channels, `AttributeProcessor`, and `NotificationListener` for you.

This package also exposes provider discovery metadata in `composer.json`:

```json
"extra": {
  "monkeyslegion": {
    "providers": [
      "MonkeysLegion\\Notifications\\Providers\\NotificationServiceProvider"
    ]
  }
}
```

So if your bootstrap supports MonkeysLegion provider discovery, this provider can be auto-registered.
The provider loads channel dependencies only when used; it does not need a view renderer to boot CLI commands. Templated mail still requires a configured `Renderer` in the process that sends it (including queue workers).

Mail and database channels are registered by default. Set `notifications.database.table` to change the database table. To enable `slack`, `teams`, `webhook`, `sms` or `push`, add those names to `notifications.channels`. Your notifiable's `routeNotificationFor()` method gives the destination: a URL, a phone number or device tokens.

## 📖 Basic Usage

### 1. Define a Notification

```php
namespace App\Notifications;

use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\Messages\MailMessage;
use MonkeysLegion\Queue\Contracts\ShouldQueue; // Optional: for background sending

class InvoicePaid implements NotificationInterface, ShouldQueue
{
    public function __construct(public float $amount) {}

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Invoice Paid')
            ->line("You have paid an invoice of ${$this->amount}")
            ->action('View Invoice', 'https://example.com/invoice/1');
    }

    public function toDatabase($notifiable): array
    {
        return [
            'amount' => $this->amount,
            'message' => "Invoice of ${$this->amount} paid."
        ];
    }
}
```

### 2. Prepare your Notifiable Model

```php
use MonkeysLegion\Notifications\Traits\Notifiable;

class User
{
    use Notifiable;

    public string $email = 'user@example.com';
}
```

### 3. Send the Notification

```php
$user->notify(new InvoicePaid(99.99));
```

### 4. Attribute Triggers (Advanced)

You can automatically trigger notifications by using the `#[Notify]` attribute on your entities or their properties.

```php
use MonkeysLegion\Notifications\Attributes\Notify;
use App\Notifications\LowBalanceWarning;

class Account
{
    use Notifiable;

    #[Notify(LowBalanceWarning::class)]
    public float $balance = 10.00;
}
```

The `AttributeProcessor` scans for these triggers during event lifespan. For more detailed examples and advanced usage (including private getters and global listener mapping), check the [Notification Listener Usage Guide](notification_listener_usage.md).

## 📱 SMS

Add `sms` to `notifications.channels` and set the keys of one service:

```env
SMS_DRIVER=twilio          # or vonage

TWILIO_ACCOUNT_SID=AC...
TWILIO_AUTH_TOKEN=
TWILIO_FROM=+15005550006   # a number, a sender name, or a messaging service (MG...)

VONAGE_API_KEY=
VONAGE_API_SECRET=
VONAGE_FROM=MyShop
```

```php
use MonkeysLegion\Notifications\Messages\SmsMessage;

// In the notifiable: with a plus sign and the country code
public function routeNotificationForSms(): ?string
{
    return $this->phone; // +14155550123
}

// In the notification, with 'sms' in via()
public function toSms($notifiable): SmsMessage
{
    return new SmsMessage("Your order {$this->number} is on its way.");
}
```

Without `toSms()`, the channel sends `message` from `toArray()`. A person without a number gets nothing. An empty text or a number without a country code throws `CouldNotSendNotification`. The channel does not try again by itself, because that could send and charge a message twice.

## 🔔 Push

Add `push` to `notifications.channels`. Use FCM for Android, web, and Apple apps with Firebase. Use APNs for Apple apps without Firebase. You can use both.

```env
PUSH_DEFAULT=fcm                            # the service of tokens that are plain text

FCM_CREDENTIALS=/run/secrets/firebase.json  # service account file, or its content

APNS_TEAM_ID=
APNS_KEY_ID=
APNS_TOPIC=com.example.app
APNS_PRIVATE_KEY=/run/secrets/AuthKey.p8    # file, or its content
APNS_SANDBOX=false                          # true for apps that Xcode installed
```

```php
use MonkeysLegion\Notifications\Messages\PushMessage;
use MonkeysLegion\Notifications\Push\DeviceToken;

// In the notifiable: one token or a list
public function routeNotificationForPush(): array
{
    return [
        'token-of-the-default-service',
        DeviceToken::apns($this->iphoneToken),
    ];
}

// In the notification, with 'push' in via()
public function toPush($notifiable): PushMessage
{
    return (new PushMessage('Order shipped', "Order {$this->number} is on its way."))
        ->data(['order' => $this->number])
        ->badge(1)
        ->sound()
        ->ttl(3600)
        ->collapseKey('order');
}
```

There are also `image()` and `lowPriority()`. A message with only `data()` is silent. Without `toPush()`, the channel sends `title` and `message` from `toArray()`.

Each device gets its own request. When one fails, the others still get the message, and the channel throws `CouldNotSendNotification` at the end.

When an app is removed from a device, its token never works again. The channel does not count that as a failure. It dispatches `PushTokenExpired`, so delete the token there:

```php
use MonkeysLegion\Notifications\Events\PushTokenExpired;

$listenerProvider->add(PushTokenExpired::class, function (PushTokenExpired $event) use ($devices): void {
    $devices->deleteByToken($event->token->token);
});
```

SMS and push need `ext-curl`. Push also needs `ext-openssl`, and APNs needs cURL with HTTP/2.

For another service, implement `SmsTransportInterface` or `PushTransportInterface` and register the channel with `extend()`:

```php
$manager->extend('sms', fn () => new SmsChannel(new MyTransport()));
```

## 🔌 Custom Channels (Open Channels)

MonkeysLegion Notifications is an **open channels package**. This means you can easily extend it by adding your own delivery channels (e.g., Discord).

To register a custom channel, use the `extend` method on the `NotificationManager`:

```php
$notificationManager->extend('my-channel', function () {
    return new MyCustomChannel(/* dependencies */);
});
```

The callable must return an instance that implements the `MonkeysLegion\Notifications\Channels\ChannelInterface`.

## 📦 Project Structure

```text
monkeyslegion-notifications/
├── src/
│   ├── Attributes/
│   │   ├── Notify.php              # Attribute-driven triggers
│   │   └── AttributeProcessor.php  # Logic to scan and trigger
│   ├── Channels/
│   │   ├── ChannelInterface.php    # Blueprint for all drivers
│   │   ├── DatabaseChannel.php     # Logic for saving to DB
│   │   ├── MailChannel.php         # Logic for sending emails
│   │   ├── PushChannel.php         # Push messages to phones
│   │   ├── SlackChannel.php        # Slack webhooks
│   │   ├── SmsChannel.php          # Text messages
│   │   ├── TeamsChannel.php        # Microsoft Teams webhooks
│   │   └── WebhookChannel.php      # Signed webhooks
│   ├── Contracts/
│   │   ├── NotifiableInterface.php # For entities that receive notifications
│   │   └── NotificationInterface.php # For the notification classes themselves
│   ├── Events/
│   │   ├── NotificationSent.php    # PSR-14 event
│   │   ├── NotificationFailed.php  # PSR-14 event
│   │   └── PushTokenExpired.php    # PSR-14 event
│   ├── Exceptions/
│   │   └── CouldNotSendNotification.php
│   ├── Http/                       # Client for the SMS and push services
│   ├── Jobs/
│   │   └── SendNotificationJob.php  # Queue wrapper
│   ├── Messages/
│   │   ├── MailMessage.php         # Fluent builder for mail content
│   │   └── DatabaseMessage.php     # Formatter for DB arrays
│   ├── Push/                       # FCM and APNs
│   ├── Sms/                        # Twilio and Vonage
│   ├── Traits/
│   │   └── Notifiable.php          # The "Glue" for your User/Entity models
│   └── NotificationManager.php     # The "Dispatcher" (Entry point)
├── database/
│   └── migrations/                 # Default sql migrations for DB channel
├── config/
│   ├── notifications.mlc           # MonkeysLegion Config format
│   └── notifications.php           # PHP array config using $_ENV
```

## 📡 Scope & Integration

This package is designed as a **Producer**. It formats messages and submits them to the respective underlying systems:

- **Queue**: If a notification implements `ShouldQueue`, it is wrapped in a `SendNotificationJob` and handed to `MonkeysLegion-Queue`.
    - > [!NOTE] Implement the `ShouldSync` interface to force immediate execution. For full details on the queue system, visit the [MonkeysLegion Queue Documentation](https://monkeyslegion.com/docs/packages/queue).
- **Database**: Records are persisted using `MonkeysLegion-Query`.
- **Mail**: Content is handed over to `MonkeysLegion-Mail`.

---
Made with ❤️ by MonkeysLegion
