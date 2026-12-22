<?php

declare(strict_types=1);

// A one-connection HTTPS stub for FormNotification tests: php mail-stub.php <pem> <mode>.
// Prints the bound port, answers one request, then exits. Modes: ok, big, slow, status.
[, $pem, $mode] = $argv;
$server = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $pem]]));
if ($server === false) {
    fwrite(STDERR, $error);
    exit(1);
}
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
fflush(STDOUT);
$client = stream_socket_accept($server, 20);
if ($client === false) {
    exit(1);
}
$request = '';
while (!str_contains($request, "\r\n\r\n") && ($line = fgets($client)) !== false) {
    $request .= $line;
}
$length = preg_match('/^Content-Length:\s*(\d+)/mi', $request, $match) === 1 ? (int) $match[1] : 0;
$body = $length > 0 ? fread($client, $length) : '';
file_put_contents($pem.'.request', $request.$body);

$reply = static function (string $status, string $body) use ($client): void {
    fwrite($client, "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
};
switch ($mode) {
    case 'big':
        // 160 KiB sent as ten 16 KiB writes, so the limit is crossed partway through the stream.
        $chunk = str_repeat('x', 16384);
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".(10 * strlen($chunk))."\r\nConnection: close\r\n\r\n");
        for ($i = 0; $i < 10; ++$i) {
            if (@fwrite($client, $chunk) === false) {
                break;
            }
            fflush($client);
            usleep(20000);
        }
        break;
    case 'slow':
        sleep(8);
        $reply('200 OK', '{"id":"late"}');
        break;
    case 'status':
        $reply('503 Service Unavailable', '{"message":"secret-body-text"}');
        break;
    default:
        $reply('200 OK', '{"id":"msg_1"}');
}
@fclose($client);
