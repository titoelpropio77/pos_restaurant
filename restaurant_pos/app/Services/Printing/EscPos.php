<?php

namespace App\Services\Printing;

use Illuminate\Support\Str;

/**
 * Arma un ticket en comandos ESC/POS (ticketeras térmicas Epson y compatibles) para enviarlo crudo a la impresora
 * de red (puerto 9100) a través de QZ Tray. Texto en la página de códigos PC850 (tildes y Ñ).
 */
class EscPos
{
    private const ESC = "\x1B";

    private const GS = "\x1D";

    /** Caracteres por línea con la fuente A. */
    private int $columns;

    private string $buffer;

    public function __construct(int $paperWidth = 80)
    {
        $this->columns = $paperWidth === 58 ? 32 : 48;
        // Inicializa y elige PC850 (multilingüe)
        $this->buffer = self::ESC.'@'.self::ESC.'t'."\x02";
    }

    public function columns(): int
    {
        return $this->columns;
    }

    public function align(string $align): static
    {
        $this->buffer .= self::ESC.'a'.chr(['left' => 0, 'center' => 1, 'right' => 2][$align] ?? 0);

        return $this;
    }

    public function bold(bool $on = true): static
    {
        $this->buffer .= self::ESC.'E'.chr($on ? 1 : 0);

        return $this;
    }

    /** Tamaño de letra: 1 normal, 2 doble alto y ancho. */
    public function size(int $width = 1, int $height = 1): static
    {
        $this->buffer .= self::GS.'!'.chr((max(1, min(8, $width)) - 1) << 4 | (max(1, min(8, $height)) - 1));

        return $this;
    }

    /** Texto blanco sobre negro. */
    public function inverse(bool $on = true): static
    {
        $this->buffer .= self::GS.'B'.chr($on ? 1 : 0);

        return $this;
    }

    public function line(string $text = ''): static
    {
        $this->buffer .= self::encode($text)."\n";

        return $this;
    }

    /** Texto largo partido en líneas del ancho del papel (con letra de ancho $width). */
    public function wrap(string $text, int $width = 1): static
    {
        foreach (self::split($text, intdiv($this->columns, $width)) as $line) {
            $this->line($line);
        }

        return $this;
    }

    /** Texto a la izquierda y a la derecha en la misma línea (por ejemplo «TOTAL Bs» y el importe). */
    public function columnsLine(string $left, string $right, int $width = 1): static
    {
        $max = intdiv($this->columns, $width);
        $lines = self::split($left, max(1, $max - mb_strlen($right) - 1));
        $first = array_shift($lines);

        $this->line(self::pad($first, $max - mb_strlen($right)).$right);
        foreach ($lines as $line) {
            $this->line($line);
        }

        return $this;
    }

    /** Cantidad, descripción (partida en varias líneas con sangría) y, opcional, importe. */
    public function item(string $quantity, string $name, ?string $amount = null, int $width = 1): static
    {
        $max = intdiv($this->columns, $width);
        $qtyWidth = max(3, mb_strlen($quantity) + 1);
        $amountWidth = $amount !== null ? mb_strlen($amount) + 1 : 0;
        $nameWidth = max(4, $max - $qtyWidth - $amountWidth);

        foreach (self::split($name, $nameWidth) as $i => $text) {
            $row = self::pad($i === 0 ? $quantity : '', $qtyWidth).self::pad($text, $nameWidth);
            if ($i === 0 && $amount !== null) {
                $row .= str_pad($amount, $amountWidth, ' ', STR_PAD_LEFT);
            }
            $this->line(rtrim($row));
        }

        return $this;
    }

    public function rule(string $char = '-'): static
    {
        return $this->line(str_repeat($char, $this->columns));
    }

    public function feed(int $lines = 1): static
    {
        $this->buffer .= self::ESC.'d'.chr(max(0, min(255, $lines)));

        return $this;
    }

    /** Código QR nativo de la impresora (modelo 2). */
    public function qr(string $data, int $moduleSize = 6): static
    {
        $length = strlen($data) + 3;
        $this->buffer .= self::GS."(k\x04\x00\x31\x41\x32\x00"                     // modelo 2
            .self::GS."(k\x03\x00\x31\x43".chr($moduleSize)                          // tamaño del módulo
            .self::GS."(k\x03\x00\x31\x45\x31"                                       // corrección de errores M
            .self::GS.'(k'.chr($length % 256).chr(intdiv($length, 256))."\x31\x50\x30".$data
            .self::GS."(k\x03\x00\x31\x51\x30";                                      // imprime

        return $this->line();
    }

    /** Avanza el papel y lo corta (corte parcial). */
    public function cut(): static
    {
        $this->buffer .= self::ESC.'d'."\x04".self::GS.'V'."\x42\x00";

        return $this;
    }

    public function append(EscPos $other): static
    {
        // Sin el inicializador del otro ticket: ya está al inicio de éste
        $this->buffer .= substr($other->buffer, 5);

        return $this;
    }

    public function bytes(): string
    {
        return $this->buffer;
    }

    public function base64(): string
    {
        return base64_encode($this->buffer);
    }

    /** UTF-8 a PC850; lo que no existe en esa página se translitera. */
    public static function encode(string $text): string
    {
        $map = [
            'á' => "\xA0", 'é' => "\x82", 'í' => "\xA1", 'ó' => "\xA2", 'ú' => "\xA3", 'ñ' => "\xA4", 'Ñ' => "\xA5",
            'ü' => "\x81", 'Ü' => "\x9A", 'Á' => "\xB5", 'É' => "\x90", 'Í' => "\xD6", 'Ó' => "\xE0", 'Ú' => "\xE9",
            '¿' => "\xA8", '¡' => "\xAD", '°' => "\xF8", 'º' => "\xA7", 'ª' => "\xA6", '·' => "\xFA", '→' => '->',
        ];
        $out = '';
        foreach (mb_str_split($text) as $char) {
            $out .= $map[$char] ?? (strlen($char) === 1 ? $char : Str::ascii($char));
        }

        return $out;
    }

    /** Completa con espacios a $width caracteres visibles. */
    private static function pad(string $text, int $width): string
    {
        return $text.str_repeat(' ', max(0, $width - mb_strlen($text)));
    }

    /**
     * Parte un texto en líneas de hasta $width caracteres (cuenta caracteres, no bytes), cortando en espacios.
     *
     * @return string[]
     */
    private static function split(string $text, int $width): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($text)) as $paragraph) {
            $current = '';
            foreach (preg_split('/\s+/u', trim($paragraph)) as $word) {
                while (mb_strlen($word) > $width) {
                    if ($current !== '') {
                        $lines[] = $current;
                        $current = '';
                    }
                    $lines[] = mb_substr($word, 0, $width);
                    $word = mb_substr($word, $width);
                }
                $candidate = $current === '' ? $word : $current.' '.$word;
                if (mb_strlen($candidate) > $width) {
                    $lines[] = $current;
                    $current = $word;
                } else {
                    $current = $candidate;
                }
            }
            $lines[] = $current;
        }

        return $lines ?: [''];
    }
}
