<?php

/*
 * Makes the broker reachable on a port that is open on IPv4 only. Prints the address, serves one
 * connection and exits. Usage: php ipv4_relay.php <broker host> <broker port>
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), PHP_EOL;

$client = stream_socket_accept($server, 10);
$broker = stream_socket_client("tcp://$argv[1]:$argv[2]", $errno, $error, 10);

while ($client && $broker) {
    $read = [$client, $broker];
    $write = $except = null;
    stream_select($read, $write, $except, null);
    foreach ($read as $source) {
        $data = fread($source, 8192);
        if ($data === '' || $data === false) {
            exit;
        }
        fwrite($source === $client ? $broker : $client, $data);
    }
}
