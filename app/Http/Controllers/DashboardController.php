<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventPhoto;
use App\Models\Order;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        $user = Auth::user();

        if (! $user->is_photographer()) {
            $customer_orders = Order::query()->where('buyer_email', $user->email)->where('status', 'paid');

            return view('dashboard', [
                'role' => 'customer',
                // Só eventos da vitrine: os demais circulam apenas por link ou código.
                'featured_events' => Event::query()
                    ->inCatalog()
                    ->latest()
                    ->limit(3)
                    ->get(),
                // Mesma regra de Minhas compras: pedidos achados pelo e-mail só com o e-mail confirmado.
                'customer_orders' => $user->hasVerifiedEmail()
                    ? $customer_orders->clone()->with('event')->latest()->limit(5)->get()
                    : collect(),
                'customer_orders_count' => $user->hasVerifiedEmail() ? $customer_orders->clone()->count() : 0,
            ]);
        }

        $events_query = Event::query()->visibleTo($user);

        $event_ids = (clone $events_query)->pluck('id');
        $paid_orders = Order::query()->whereIn('event_id', $event_ids)->where('status', 'paid');

        $recent_events = (clone $events_query)->withCount('photos')->latest()->limit(5)->get();

        return view('dashboard', [
            'role' => $user->role,
            'total_events' => $event_ids->count(),
            'total_photos' => EventPhoto::query()->whereIn('event_id', $event_ids)->count(),
            'total_sales' => (clone $paid_orders)->count(),
            'total_revenue' => (clone $paid_orders)->sum('total_amount'),
            'recent_events' => $recent_events,
            'published_event' => (clone $events_query)->where('status', 'published')->latest()->first(),
            'recent_sales' => (clone $paid_orders)->with('event')->latest('paid_at')->limit(5)->get(),
        ]);
    }
}
