<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Supplier extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $primaryKey = 'id';
    public $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'name',
        'supplier_code',
        'primary_category',
        'contact_name',
        'email',
        'phone',
        'whatsapp',
        'address',
        'delivery_days',
        'order_cutoff_time',
        'lead_time_days',
        'min_order_value',
        'payment_terms_days',
        'tax_registration',
        'bank_details',
        'default_tax_rate',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'delivery_days' => 'array',
            'min_order_value' => 'decimal:2',
            'default_tax_rate' => 'decimal:3',
            'lead_time_days' => 'integer',
            'payment_terms_days' => 'integer',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(fn ($m) => $m->id = $m->id ?: (string) Str::uuid());
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class)->orderByDesc('created_at');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class)->orderByDesc('invoice_date');
    }
}
