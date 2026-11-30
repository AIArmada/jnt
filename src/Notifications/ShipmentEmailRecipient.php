<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Notifications;

use Illuminate\Notifications\RoutesNotifications;

/**
 * Mail recipient resolved from an order metadata email address.
 *
 * A named class (rather than an anonymous one) so queued shipment
 * notifications can serialize their notifiable.
 */
final class ShipmentEmailRecipient
{
    use RoutesNotifications;

    public function __construct(public readonly string $email) {}

    public function getKey(): string
    {
        return $this->email;
    }

    public function routeNotificationForMail(): string
    {
        return $this->email;
    }
}
