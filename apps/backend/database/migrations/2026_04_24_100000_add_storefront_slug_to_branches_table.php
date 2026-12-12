<?php

use App\Models\Branch;
use App\Support\BranchSubdomain;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('storefront_slug', 80)
                ->nullable()
                ->after('name')
                ->comment('Globally unique public slug for /v1/storefront/{slug}');
        });

        $this->backfillStorefrontSlugs();

        Schema::table('branches', function (Blueprint $table): void {
            $table->unique('storefront_slug', 'uq_branches_storefront_slug');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropUnique('uq_branches_storefront_slug');
            $table->dropColumn('storefront_slug');
        });
    }

    private function backfillStorefrontSlugs(): void
    {
        $rows = DB::table('branches')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'name']);

        $taken = [];

        foreach ($rows as $row) {
            $base = BranchSubdomain::fromBranch(new Branch(['name' => $row->name]));
            $slug  = $base;
            $n     = 2;

            while (
                isset($taken[$slug])
                || DB::table('branches')->where('storefront_slug', $slug)->exists()
            ) {
                $suffix = '-' . $n++;
                $slug   = self::truncateSlug($base, $suffix);
            }

            $taken[$slug] = true;

            DB::table('branches')->where('id', $row->id)->update([
                'storefront_slug' => $slug,
            ]);
        }
    }

    private static function truncateSlug(string $base, string $suffix): string
    {
        $max = 63;
        if (strlen($base) + strlen($suffix) <= $max) {
            return $base . $suffix;
        }

        $keep = max(1, $max - strlen($suffix));

        return substr($base, 0, $keep) . $suffix;
    }
};
