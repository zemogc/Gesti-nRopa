<?php

namespace App\Rules;

use Closure;
use DateTimeImmutable;
use Exception;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Como after_or_equal, pero compara el dia de calendario escrito en cada fecha, que es lo que usan
 * los filtros. after_or_equal compara instantes: "desde=2026-11-30T10:00&hasta=2026-11-30" o una
 * fecha con desfase horario daban 422 aunque las dos fechas son el mismo dia.
 */
class DiaNoAnteriorA implements DataAwareRule, ValidationRule
{
    private array $datos = [];

    public function __construct(private readonly string $campo) {}

    public function setData(array $data): static
    {
        $this->datos = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $inicio = self::dia($this->datos[$this->campo] ?? null);
        $fin = self::dia($value);

        // Si alguna no es una fecha, ya la rechaza la regla "date"
        if ($inicio !== null && $fin !== null && $fin < $inicio) {
            $fail('validation.after_or_equal')->translate(['date' => $this->campo]);
        }
    }

    /**
     * [ano, mes, dia] tal como se escribio (con su desfase, sin pasarlo a otra zona). Se compara como
     * arreglo y no como texto "Y-m-d" porque el ano puede tener mas de 4 cifras o ser negativo.
     */
    private static function dia(mixed $fecha): ?array
    {
        if (! is_string($fecha) || $fecha === '') {
            return null;
        }

        try {
            $fecha = new DateTimeImmutable($fecha);
        } catch (Exception) {
            return null;
        }

        return [(int) $fecha->format('Y'), (int) $fecha->format('n'), (int) $fecha->format('j')];
    }
}
