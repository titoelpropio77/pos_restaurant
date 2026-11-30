<?php

namespace App\Admin;

use App\Support\SpreadsheetFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Carga masiva de un catálogo desde Excel o CSV (definición 'import' en App\Admin\Catalogs).
 *
 * La definición indica:
 *  - columns:  [encabezado del archivo => campo del formulario]
 *  - defaults: valores para las celdas vacías
 *  - unique:   campo (o lista de campos, p. ej. mesa + sucursal) que identifica el registro, sin
 *              distinguir mayúsculas. Si ya existe, la fila actualiza sus otros campos y las celdas
 *              vacías conservan el valor actual.
 *  - existing: opcional, fn (Builder $q) que limita los registros que se pueden actualizar
 *              (p. ej. excluir las mesas eliminadas)
 *  - help:     [encabezado => explicación] para el modal y la hoja de instrucciones
 *  - example:  filas de ejemplo de la plantilla (o fn () que las devuelve)
 *
 * El campo 'sequence' del catálogo (p. ej. el orden) vacío continúa desde el mayor existente,
 * por sucursal si el catálogo es por sucursal ('branch').
 * Es todo o nada: si una fila tiene errores no se guarda ninguna.
 */
class CatalogImport
{
    /** @return array<string, string> encabezado => explicación */
    public static function columns(array $def): array
    {
        $columns = [];
        foreach ($def['import']['columns'] as $header => $field) {
            $columns[$header] = $def['import']['help'][$header] ?? $def['fields'][$field][0];
        }

        return $columns;
    }

    public static function template(array $def): StreamedResponse
    {
        $lists = [];
        foreach ($def['import']['columns'] as $header => $field) {
            if ($def['fields'][$field][1] === 'select' && isset($def['fields'][$field][3])) {
                $lists[$header] = array_values(static::options($def['fields'][$field]));
            }
        }

        return SpreadsheetFile::template('plantilla-'.$def['slug'], $def['title'], static::columns($def), value($def['import']['example'] ?? []), $lists);
    }

    /**
     * @return array{created: int, updated: int}
     *
     * @throws ValidationException
     */
    public static function run(array $def, UploadedFile $file): array
    {
        $import = $def['import'];
        $rows = SpreadsheetFile::read($file, array_keys($import['columns']));
        $errors = [];
        $records = [];
        $seen = [];
        $unique = (array) ($import['unique'] ?? []);
        $keyOf = fn (array $values) => implode("\0", array_map(fn ($v) => mb_strtolower(trim((string) $v)), $values));
        $existing = [];
        if ($unique) {
            $query = $def['model']::query();
            if (isset($import['existing'])) {
                ($import['existing'])($query);
            }
            $existing = $query->get()
                ->keyBy(fn ($m) => $keyOf(array_map(fn ($f) => $m->getRawOriginal($f), $unique)))
                ->all();
        }

        // El orden vacío continúa desde el mayor existente (de la sucursal en los catálogos por sucursal)
        $sequence = $def['sequence'] ?? null;
        $byBranch = $def['branch'] ?? false;
        $next = [];
        $maxFor = function (string $group) use ($def, $sequence, $byBranch): int {
            $query = $def['model']::query();
            if ($byBranch) {
                if (! ctype_digit($group)) {
                    return 0; // sucursal inválida: la validación de la fila la rechaza
                }
                $query->where('branch_id', (int) $group);
            }

            return (int) $query->max($sequence);
        };

        // En los select el valor debe ser una de las opciones (p. ej. una unidad registrada)
        // y el error dice qué se escribió y qué opciones hay
        $rules = [];
        $messages = [];
        foreach ($import['columns'] as $field) {
            $rules[$field] = $def['fields'][$field][2];
            if ($def['fields'][$field][1] === 'select' && isset($def['fields'][$field][3])) {
                $options = static::options($def['fields'][$field]);
                // Que sea una opción antes de las reglas exists (un texto como «NO EXISTE» contra
                // un id falla en PostgreSQL), y que se detenga en el primer error
                $parts = explode('|', $rules[$field]);
                $exists = array_filter($parts, fn ($r) => str_starts_with($r, 'exists:'));
                $rules[$field] = ['bail', ...array_diff($parts, $exists), Rule::in(array_map('strval', array_keys($options))), ...$exists];
                $messages["{$field}.in"] = mb_strtolower($def['fields'][$field][0]).' «:input» no existe. Use: '.static::choices($options).'.';
            }
        }

        foreach ($rows as $line => $cells) {
            $values = [];
            foreach ($import['columns'] as $header => $field) {
                $value = $cells[$header] ?? '';
                $values[$field] = $value === '' ? '' : static::option($def['fields'][$field], $value);
            }

            $keyValues = array_map(fn ($f) => $values[$f] ?? '', $unique);
            $key = $unique && ! in_array('', $keyValues, true) ? $keyOf($keyValues) : '';
            $model = $key !== '' ? ($existing[$key] ?? null) : null;

            $data = [];
            foreach ($import['columns'] as $field) {
                if ($values[$field] !== '') {
                    $data[$field] = $values[$field];
                } elseif ($model) {
                    // Al actualizar, la celda vacía deja el valor que ya tenía
                    $data[$field] = $model->getRawOriginal($field);
                } else {
                    $data[$field] = $import['defaults'][$field] ?? null;
                }
            }
            foreach ($model ? $unique : [] as $field) {
                $data[$field] = $model->getRawOriginal($field);
            }

            if ($sequence) {
                $group = $byBranch ? (string) ($data['branch_id'] ?? '') : '';
                $next[$group] ??= $maxFor($group);
                if ($data[$sequence] === null) {
                    $data[$sequence] = ++$next[$group];
                } elseif (is_numeric($data[$sequence])) {
                    $next[$group] = max($next[$group], (int) $data[$sequence]);
                }
            }

            $validator = Validator::make(
                $data,
                $rules,
                $messages,
                array_map(fn ($f) => mb_strtolower($f[0]), $def['fields']),
            );

            foreach ($validator->errors()->all() as $message) {
                $errors[] = "Fila {$line}: {$message}";
            }

            if ($key !== '') {
                if (isset($seen[$key])) {
                    // En los select (p. ej. la sucursal) se muestra lo escrito, no el id
                    $repeated = implode(' / ', array_map(
                        fn ($f) => $def['fields'][$f][1] === 'select' ? ($cells[array_search($f, $import['columns'], true)] ?? '') : $data[$f],
                        $unique,
                    ));
                    $errors[] = "Fila {$line}: «{$repeated}» está repetido en la fila {$seen[$key]}.";
                }
                $seen[$key] ??= $line;
            }

            $records[] = [$model, $data];
        }

        if ($errors) {
            throw ValidationException::withMessages(['file' => array_slice($errors, 0, 50)]);
        }

        $created = 0;
        DB::transaction(function () use ($def, $records, &$created) {
            foreach ($records as [$model, $data]) {
                $isNew = $model === null;
                $record = $isNew ? $def['model']::create($data) : tap($model)->update($data);
                $created += (int) $isNew;
                if (isset($def['after'])) {
                    ($def['after'])($record, $isNew);
                }
            }
        });

        return ['created' => $created, 'updated' => count($records) - $created];
    }

    private static function options(array $field): array
    {
        return is_callable($field[3]) ? ($field[3])() : $field[3];
    }

    /** Opciones para el mensaje de error: "KILOGRAMO (KG)", o sólo la etiqueta si coincide con la clave. */
    private static function choices(array $options): string
    {
        return collect($options)
            ->map(fn ($label, $key) => mb_strtolower((string) $label) === mb_strtolower((string) $key) ? (string) $label : "{$label} ({$key})")
            ->implode(', ');
    }

    /** En los campos select acepta la clave o la etiqueta de la opción ("Activo" → ACTIVE). */
    private static function option(array $field, string $value): string
    {
        if ($field[1] !== 'select' || ! isset($field[3])) {
            return $value;
        }

        foreach (static::options($field) as $key => $label) {
            if (mb_strtolower((string) $key) === mb_strtolower($value) || mb_strtolower((string) $label) === mb_strtolower($value)) {
                return (string) $key;
            }
        }

        return $value;
    }
}
