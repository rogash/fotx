<x-mail::message>
# Pagamento aprovado para pedido cancelado

O Mercado Pago aprovou um pagamento de um pedido que já estava cancelado, provavelmente porque o evento foi encerrado. O pedido **não** foi marcado como pago e as fotos podem já ter sido apagadas, então o comprador não vai receber nada.

- **Evento:** {{ $event_name }}
- **Pedido:** {{ $public_id }}
- **Pagamento no Mercado Pago:** {{ $payment_reference }}
- **Valor do pedido:** {{ $total }}

**O que fazer:** estornar o pagamento pelo painel do Mercado Pago e, se quiser, avisar o comprador.

<x-mail::button :url="$order_url">
Ver pedido no painel
</x-mail::button>
</x-mail::message>
