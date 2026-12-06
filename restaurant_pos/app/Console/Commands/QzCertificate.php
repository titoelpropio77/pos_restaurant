<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Genera el certificado autofirmado y la llave privada con los que el POS firma las peticiones a QZ Tray.
 */
class QzCertificate extends Command
{
    protected $signature = 'qz:certificate {--force : Reemplaza el certificado existente}';

    protected $description = 'Genera el certificado de QZ Tray para imprimir sin que pida permiso';

    public function handle(): int
    {
        $certificatePath = config('pos.qz.certificate');
        $keyPath = config('pos.qz.private_key');

        if (is_file($certificatePath) && ! $this->option('force')) {
            $this->warn("Ya existe {$certificatePath}. Use --force para reemplazarlo (habrá que volver a copiarlo en cada caja).");

            return self::FAILURE;
        }

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'Mesatek POS', 'organizationName' => 'Mesatek', 'countryName' => 'BO'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 3650, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));

        openssl_x509_export($certificate, $certificateText);
        openssl_pkey_export($key, $keyText);

        foreach ([$certificatePath => $certificateText, $keyPath => $keyText] as $path => $content) {
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }
            file_put_contents($path, $content);
        }
        chmod($keyPath, 0640);

        $this->info('Certificado generado (vale 10 años).');
        $this->line("  Certificado: {$certificatePath}");
        $this->line("  Llave:       {$keyPath}");
        $this->newLine();
        $this->line('En cada computadora de caja con QZ Tray:');
        $this->line('  1. Copie el certificado a la carpeta de QZ Tray con el nombre override.crt');
        $this->line('     (Windows: C:\\Program Files\\QZ Tray\\override.crt).');
        $this->line('  2. Reinicie QZ Tray (clic derecho en el ícono > Exit y vuelva a abrirlo).');
        $this->line('Desde entonces QZ Tray imprime sin pedir «Permitir».');

        return self::SUCCESS;
    }
}
