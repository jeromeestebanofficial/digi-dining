<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Public aggregates for marketing / landing page (no auth).
 */
class MarketingStatsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $restaurantsCount = Tenant::query()->where('is_active', true)->count();

        $ordersCount = Order::query()->count();

        $avgRating = null;
        if (Schema::hasTable('order_feedback')) {
            $avg = DB::table('order_feedback')->avg('rating');
            $avgRating = $avg !== null ? round((float) $avg, 1) : null;
        }

        return response()->json([
            'data' => [
                'restaurants_count' => $restaurantsCount,
                'orders_count' => $ordersCount,
                'avg_rating' => $avgRating,
                'feedback_count' => Schema::hasTable('order_feedback')
                    ? (int) DB::table('order_feedback')->count()
                    : 0,
            ],
        ]);
    }
}
