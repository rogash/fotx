<?php

namespace App\Http;

/**
 * O app fica atrás da Cloudflare: sem confiar nela, request()->ip() devolve o IP do
 * proxy e os limites por IP (código de acesso, buscas, mídia) valem para todos juntos.
 * Só esses endereços podem informar o IP real em X-Forwarded-For; de qualquer outro
 * o cabeçalho é ignorado, então quem acessa a origem direto não consegue forjar IP.
 */
class TrustedProxies
{
    // Faixas oficiais em https://www.cloudflare.com/ips-v4 e /ips-v6 (conferidas em 19/12/2026).
    public const CLOUDFLARE = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    // Proxy no próprio servidor (nginx com proxy_pass, cloudflared): só processos locais conectam.
    public const LOOPBACK = [
        '127.0.0.1',
        '::1',
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [...self::CLOUDFLARE, ...self::LOOPBACK];
    }
}
