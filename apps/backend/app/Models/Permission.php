<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'name',
        'group',
        'description',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    /**
     * All defined permissions grouped by module.
     * Single source of truth — seeder + frontend config derive from this.
     */
    public const MATRIX = [
        'dashboard' => [
            'dashboard.view' => 'View dashboard metrics',
        ],
        'branches' => [
            'branches.view' => 'View branches',
            'branches.create' => 'Create new branches',
            'branches.update' => 'Update branch settings',
        ],
        'staff' => [
            'staff.view' => 'View staff list',
            'staff.invite' => 'Invite new staff members',
            'staff.update' => 'Update staff roles',
            'staff.deactivate' => 'Deactivate staff accounts',
            'staff.transfer' => 'Transfer staff between branches',
        ],
        'menu' => [
            'menu.view' => 'View menu categories and items',
            'menu.create' => 'Create menu items',
            'menu.update' => 'Update menu items',
            'menu.delete' => 'Delete menu items',
            'menu.bulk_toggle' => 'Bulk toggle item availability',
        ],
        'orders' => [
            'orders.view' => 'View orders',
            'orders.create' => 'Create new orders',
            'orders.cancel' => 'Cancel orders',
            'orders.void' => 'Void completed orders',
        ],
        'kds' => [
            'kds.view' => 'View kitchen display',
            'kds.advance' => 'Advance order status on KDS',
        ],
        'payments' => [
            'payments.view' => 'View payment history',
            'payments.refund' => 'Issue refunds',
        ],
        'reports' => [
            'reports.view' => 'View reports',
            'reports.export' => 'Export report data',
        ],
        'billing' => [
            'billing.view' => 'View subscription and billing',
            'billing.manage' => 'Manage subscription plans',
        ],
        'inventory' => [
            'inventory.view' => 'View inventory items and stock levels',
            'inventory.adjust' => 'Adjust stock, restock, log waste, and perform counts',
            'inventory.manage' => 'Create inventory items, update thresholds, and manage alerts',
        ],
        'settings' => [
            'settings.view' => 'View tenant settings',
            'settings.update' => 'Update tenant settings',
        ],
        'feedback' => [
            'feedback.submit' => 'Submit in-app feedback and bug reports',
            'feedback.review' => 'View and triage feedback reports for the tenant',
        ],
        'tables' => [
            'tables.view' => 'View tables and QR codes',
            'tables.create' => 'Create new tables',
            'tables.update' => 'Update table details',
            'tables.delete' => 'Deactivate or delete tables',
            'tables.qr.manage' => 'Generate and regenerate QR codes',
            'tables.transfer' => 'Transfer active table sessions to another table',
            'tables.session.start' => 'Manually start a table session when no QR or POS order started one',
            'tables.session.end' => 'End table sessions and mark table available for new guests',
            'tables.timer' => 'Start and stop seat timers on table sessions',
        ],
    ];

    /**
     * Permissions granted to each system role.
     * Owner gets everything; others get a subset.
     */
    public const ROLE_DEFAULTS = [
        'owner' => '*', // all permissions

        'manager' => [
            'dashboard.view',
            'branches.view',
            'branches.update',
            'staff.view',
            'staff.invite',     // can only invite staff (enforced in service layer)
            'staff.update',
            'staff.deactivate',
            'staff.transfer',
            'menu.view',
            'menu.create',
            'menu.update',
            'menu.delete',
            'menu.bulk_toggle',
            'orders.view',
            'orders.create',
            'orders.cancel',
            'orders.void',
            'kds.view',
            'kds.advance',
            'payments.view',
            'payments.refund',
            'reports.view',
            'reports.export',
            'inventory.view',
            'inventory.adjust',
            'inventory.manage',
            'settings.view',
            'feedback.submit',
            'tables.view',
            'tables.create',
            'tables.update',
            'tables.delete',
            'tables.qr.manage',
            'tables.transfer',
            'tables.session.start',
            'tables.session.end',
            'tables.timer',
        ],

        'staff' => [
            'menu.view',
            'orders.view',
            'orders.create',
            'kds.view',
            'kds.advance',
            'feedback.submit',
        ],
    ];

    /**
     * Flatten the MATRIX to a simple [name => description] map.
     */
    public static function allNames(): array
    {
        $flat = [];
        foreach (self::MATRIX as $perms) {
            foreach ($perms as $name => $desc) {
                $flat[$name] = $desc;
            }
        }

        return $flat;
    }
}
