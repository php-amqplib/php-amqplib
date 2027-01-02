<?php

namespace PhpAmqpLib\Tests\Unit\Wire\IO {

    /**
     * Lets a test choose the DNS answer, take IPv6 away and see which address families SocketIO tried.
     */
    class SocketFunctions
    {
        /** @var bool|null null asks the real DNS */
        public static $hasIpv6Record;

        /** @var bool|null null makes a real lookup */
        public static $hasIpv4Address;

        /** @var bool */
        public static $ipv6Supported = true;

        /** @var int[] address families that SocketIO tried */
        public static $families = [];

        public static function reset(): void
        {
            self::$hasIpv6Record = null;
            self::$hasIpv4Address = null;
            self::$ipv6Supported = true;
            self::$families = [];
        }
    }
}

// SocketIO calls these instead of the global functions
namespace PhpAmqpLib\Wire\IO {

    use PhpAmqpLib\Tests\Unit\Wire\IO\SocketFunctions;

    function checkdnsrr(string $hostname, string $type = 'MX'): bool
    {
        return SocketFunctions::$hasIpv6Record ?? \checkdnsrr($hostname, $type);
    }

    /**
     * @return array|false
     */
    function socket_addrinfo_lookup(string $host, ?string $service = null, array $hints = [])
    {
        if (SocketFunctions::$hasIpv4Address === null) {
            return \socket_addrinfo_lookup($host, $service, $hints);
        }

        return SocketFunctions::$hasIpv4Address ? ['an address'] : false;
    }

    /**
     * @return \Socket|false
     */
    function socket_create(int $domain, int $type, int $protocol)
    {
        SocketFunctions::$families[] = $domain;
        if ($domain === AF_INET6 && !SocketFunctions::$ipv6Supported) {
            return false;
        }

        return \socket_create($domain, $type, $protocol);
    }
}
