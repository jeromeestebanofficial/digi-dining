<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class SupplierService
{
    public function list(User $actor, ?string $search = null, int $perPage = 25): LengthAwarePaginator
    {
        $query = Supplier::where('tenant_id', $actor->tenant_id);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('supplier_code', 'like', "%{$search}%")
                  ->orWhere('contact_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return $query->orderBy('name')->paginate($perPage);
    }

    public function show(string $id): Supplier
    {
        return Supplier::with('purchaseOrders')->findOrFail($id);
    }

    public function create(User $actor, array $data): Supplier
    {
        return Supplier::create([
            'tenant_id'            => $actor->tenant_id,
            'name'                 => $data['name'],
            'supplier_code'        => $this->normalizeCode($data['supplier_code'] ?? null),
            'primary_category'     => $data['primary_category'] ?? null,
            'contact_name'         => $data['contact_name'] ?? null,
            'email'                => $data['email'] ?? null,
            'phone'                => $data['phone'] ?? null,
            'whatsapp'             => $data['whatsapp'] ?? null,
            'address'              => $data['address'] ?? null,
            'delivery_days'        => $data['delivery_days'] ?? null,
            'order_cutoff_time'    => $data['order_cutoff_time'] ?? null,
            'lead_time_days'       => $data['lead_time_days'] ?? null,
            'min_order_value'      => $data['min_order_value'] ?? 0,
            'payment_terms_days'   => $data['payment_terms_days'] ?? 0,
            'tax_registration'     => $data['tax_registration'] ?? null,
            'bank_details'         => $data['bank_details'] ?? null,
            'default_tax_rate'     => $data['default_tax_rate'] ?? null,
            'notes'                => $data['notes'] ?? null,
        ]);
    }

    public function update(string $id, array $data): Supplier
    {
        $supplier = Supplier::findOrFail($id);
        if (array_key_exists('supplier_code', $data)) {
            $data['supplier_code'] = $this->normalizeCode($data['supplier_code']);
        }
        $supplier->update($data);
        return $supplier->fresh();
    }

    private function normalizeCode(?string $code): ?string
    {
        if ($code === null || trim($code) === '') {
            return null;
        }

        return strtolower(trim($code));
    }

    public function delete(string $id): void
    {
        Supplier::findOrFail($id)->delete();
    }
}
