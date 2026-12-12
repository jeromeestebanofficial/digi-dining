<?php

namespace App\Support;

/**
 * Notification type keys — align with notification_preferences.type and in-app records.
 */
final class UserNotificationTypes
{
    // ── Operational ───────────────────────────────────────────────────────────
    public const OPERATIONAL_INVENTORY = 'operational.inventory';
    public const OPERATIONAL_PAYABLES  = 'operational.payables';

    // ── Orders ────────────────────────────────────────────────────────────────
    public const ORDER_PLACED  = 'order.placed';
    public const ORDER_READY   = 'order.ready';
    public const ORDER_VOIDED  = 'order.voided';

    // ── Staff ─────────────────────────────────────────────────────────────────
    public const STAFF_INVITED      = 'staff.invited';
    public const STAFF_ACCEPTED     = 'staff.accepted';
    public const STAFF_ROLE_CHANGED = 'staff.role_changed';

    // ── Billing ───────────────────────────────────────────────────────────────
    public const BILLING_PAYMENT_RECEIVED      = 'billing.payment_received';
    public const BILLING_SUBSCRIPTION_RENEWAL  = 'billing.subscription_renewal';

    // ── Supplier ──────────────────────────────────────────────────────────────
    public const SUPPLIER_PAYABLE_CREATED = 'supplier.payable_created';
    public const SUPPLIER_PAYABLE_OVERDUE = 'supplier.payable_overdue';

    // ── System ────────────────────────────────────────────────────────────────
    public const SYSTEM_GENERIC = 'system.generic';

    // ── Security ──────────────────────────────────────────────────────────────
    public const SECURITY_PIN_RESET_REQUEST = 'security.pin_reset_request';
    public const SECURITY_PIN_RESET_RESULT  = 'security.pin_reset_result';

    /**
     * All types exposed in notification preferences (one row per type per user).
     *
     * @return list<string>
     */
    public static function preferenceKeys(): array
    {
        return [
            self::ORDER_PLACED,
            self::ORDER_READY,
            self::ORDER_VOIDED,
            self::STAFF_INVITED,
            self::STAFF_ACCEPTED,
            self::STAFF_ROLE_CHANGED,
            self::BILLING_PAYMENT_RECEIVED,
            self::BILLING_SUBSCRIPTION_RENEWAL,
            self::SUPPLIER_PAYABLE_CREATED,
            self::SUPPLIER_PAYABLE_OVERDUE,
            self::OPERATIONAL_INVENTORY,
            self::OPERATIONAL_PAYABLES,
            self::SYSTEM_GENERIC,
            self::SECURITY_PIN_RESET_REQUEST,
            self::SECURITY_PIN_RESET_RESULT,
        ];
    }

    /**
     * Type-group prefix for bulk filtering (e.g. 'order' matches order.placed, order.ready, …).
     */
    public static function groupPrefix(string $type): string
    {
        return explode('.', $type, 2)[0];
    }
}
