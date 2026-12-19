<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

class OrderController extends Controller
{
    public function index(): View
    {
        $user = Auth::user();

        // Os pedidos são achados pelo e-mail digitado no checkout: sem confirmar que a
        // conta é dona desse e-mail, qualquer um veria as compras de outra pessoa.
        if (! $user->hasVerifiedEmail()) {
            redirect()->setIntendedUrl(route('customer.orders.index'));

            return view('customer.orders.index', ['orders' => null]);
        }

        $orders = Order::query()
            ->with(['event', 'items.event_photo'])
            ->where('buyer_email', $user->email)
            ->where('status', 'paid')
            ->latest()
            ->paginate(12);

        return view('customer.orders.index', compact('orders'));
    }
}
