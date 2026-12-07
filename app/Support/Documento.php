<?php

namespace App\Support;

/** CPF e CNPJ: só dígitos, validação pelos dígitos verificadores, formatação e máscara (LGPD). */
final class Documento
{
    public static function digitos(mixed $valor): string
    {
        return is_scalar($valor) ? (string) preg_replace('/\D/', '', (string) $valor) : '';
    }

    /** Conferir os dígitos verificadores? Desligado no TCC (dados fakes): só o formato. Ver config('sentinel.validar_digitos_documento'). */
    private static function conferirDigitos(): bool
    {
        return (bool) config('sentinel.validar_digitos_documento', false);
    }

    public static function cpfValido(string $digitos): bool
    {
        if (! self::conferirDigitos()) {
            return strlen($digitos) === 11;
        }
        if (strlen($digitos) !== 11 || preg_match('/^(\d)\1{10}$/', $digitos) === 1) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $soma = 0;
            for ($i = 0; $i < $t; $i++) {
                $soma += (int) $digitos[$i] * ($t + 1 - $i);
            }
            $resto = ($soma * 10) % 11 % 10;
            if ($resto !== (int) $digitos[$t]) {
                return false;
            }
        }

        return true;
    }

    public static function cnpjValido(string $digitos): bool
    {
        if (! self::conferirDigitos()) {
            return strlen($digitos) === 14;
        }
        if (strlen($digitos) !== 14 || preg_match('/^(\d)\1{13}$/', $digitos) === 1) {
            return false;
        }
        foreach ([[12, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]], [13, [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]]] as [$posicao, $pesos]) {
            $soma = 0;
            foreach ($pesos as $i => $peso) {
                $soma += (int) $digitos[$i] * $peso;
            }
            $resto = $soma % 11;
            if ((int) $digitos[$posicao] !== ($resto < 2 ? 0 : 11 - $resto)) {
                return false;
            }
        }

        return true;
    }

    /** 'cpf', 'cnpj' ou null (inválido: tamanho ou dígitos verificadores errados). */
    public static function tipo(mixed $valor): ?string
    {
        $d = self::digitos($valor);

        return match (true) {
            self::cpfValido($d) => 'cpf',
            self::cnpjValido($d) => 'cnpj',
            default => null,
        };
    }

    /** 123.456.789-09 ou 12.345.678/0001-95; texto que não é documento válido volta como veio. */
    public static function formatar(mixed $valor): string
    {
        $d = self::digitos($valor);

        return match (self::tipo($d)) {
            'cpf' => substr($d, 0, 3).'.'.substr($d, 3, 3).'.'.substr($d, 6, 3).'-'.substr($d, 9, 2),
            'cnpj' => substr($d, 0, 2).'.'.substr($d, 2, 3).'.'.substr($d, 5, 3).'/'.substr($d, 8, 4).'-'.substr($d, 12, 2),
            default => is_scalar($valor) ? (string) $valor : '',
        };
    }

    /** Para listas e auditoria: mantém os 3 primeiros e os 2 últimos dígitos (o recibo é o único lugar com o completo). */
    public static function mascarar(mixed $valor): string
    {
        $d = self::digitos($valor);
        if ($d === '') {
            return '';
        }
        if (strlen($d) < 8) {
            return Mascara::REDIGIDO;
        }

        return substr($d, 0, 3).str_repeat('*', strlen($d) - 5).substr($d, -2);
    }
}
