<?php

declare(strict_types=1);

namespace Sloop\Terminal\Tests\Fixtures;

use RuntimeException;

// A TLS connection whose other end has been closed.
final class GoneTlsPeer
{
    /**
     * @return resource
     */
    public static function open()
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(['ssl' => ['local_cert' => self::certificate()]]));
        $client = $server === false ? false : stream_socket_client(
            'tcp://' . stream_socket_get_name($server, false),
            context: stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]),
        );
        $peer   = $server === false ? false : stream_socket_accept($server);
        if ($client === false || $peer === false) {
            throw new RuntimeException('Could not connect.');
        }

        stream_set_blocking($client, false);
        stream_set_blocking($peer, false);
        $clientReady = $peerReady = 0;
        for ($i = 0; $i < 5000 && ($clientReady !== true || $peerReady !== true); $i++) {
            $clientReady = $clientReady === true ? true : stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT);
            $peerReady   = $peerReady === true ? true : stream_socket_enable_crypto($peer, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);
            usleep(1000);
        }
        if ($clientReady !== true || $peerReady !== true) {
            throw new RuntimeException('Could not start TLS.');
        }

        // Data nobody has read turns the close into a reset.
        fwrite($client, 'a');
        usleep(50_000);
        fclose($peer);
        usleep(50_000);

        return $client;
    }

    private static function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        if ($key === false) {
            throw new RuntimeException('Could not make a key.');
        }
        // openssl_csr_new() takes the key by reference.
        $signer      = $key;
        $request     = openssl_csr_new(['commonName' => 'localhost'], $key);
        $certificate = $request instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($request, null, $signer, 1) : false;
        $file        = tempnam(sys_get_temp_dir(), 'tls');
        if ($certificate === false || $file === false) {
            throw new RuntimeException('Could not make a certificate.');
        }
        openssl_x509_export_to_file($certificate, $file);
        openssl_pkey_export($signer, $pem);
        file_put_contents($file, $pem, FILE_APPEND);
        register_shutdown_function(unlink(...), $file);

        return $file;
    }
}
