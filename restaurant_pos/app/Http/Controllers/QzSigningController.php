<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Certificado y firma para QZ Tray (impresión por IP y silenciosa). QZ Tray le pide a la página el certificado
 * y que firme cada mensaje; si el certificado es de confianza para QZ Tray (override.crt), imprime sin preguntar.
 * Sin certificado configurado ambas respuestas van vacías y QZ Tray pide permiso al conectarse.
 */
class QzSigningController extends Controller
{
    public function certificate(): Response
    {
        $path = config('pos.qz.certificate');

        return $this->text(is_readable($path) ? (string) file_get_contents($path) : '');
    }

    public function sign(Request $request): Response
    {
        $message = (string) $request->query('request', '');
        $path = config('pos.qz.private_key');

        if ($message === '' || ! is_readable($path) || ! ($key = openssl_pkey_get_private((string) file_get_contents($path)))) {
            return $this->text('');
        }

        openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA512);

        return $this->text(base64_encode($signature));
    }

    private function text(string $content): Response
    {
        return response($content, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
