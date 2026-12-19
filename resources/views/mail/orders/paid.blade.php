<x-mail::message>
# Pagamento confirmado

Olá! Suas fotos do evento **{{ $event_name }}** já estão liberadas para download.

- **Pedido:** {{ $public_id }}
- **Fotos:** {{ $photos_count }}
- **Total:** {{ $total }}

<x-mail::button :url="$downloads_url">
Baixar minhas fotos
</x-mail::button>

Este link é pessoal e dá acesso às fotos do seu pedido. Não compartilhe com outras pessoas.
</x-mail::message>
