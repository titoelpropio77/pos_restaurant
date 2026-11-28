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
 *  - unique:   campo que identifica el registro (sin distinguir mayúsculas). Si ya existe, la fila
 *              actualiza sus otros campos y las celdas vacías conservan el valor actual.
 *  - help:     [encabezado => explicación] para el modal y la hoja de instrucciones
 *  - example:  filas de ejemplo de la plantilla
 *
 * El campo 'sequence' del catálogo (p. ej. el orden) vacío continúa desde el mayor existente.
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

        return SpreadsheetFile::template('plantilla-'.$def['slug'], $def['title'], static::columns($def), $def['import']['example'] ?? [], $lists);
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
        $unique = $import['unique'] ?? null;
        $existing = $unique
            ? $def['model']::query()->get()->keyBy(fn ($m) => mb_strtolower(trim((string) $m->{$unique})))->all()
            : [];

        $sequence = $def['sequence'] ?? null;
        $next = $sequence ? (int) $def['model']::query()->max($sequence) : 0;

        // En los select el valor debe ser una de las opciones (p. ej. una unidad registrada)
        // y el error dice qué se escribió y qué opciones hay
        $rules = [];
        $messages = [];
        foreach ($import['columns'] as $field) {
            $rules[$field] = $def['fields'][$field][2];
            if ($def['fields'][$field][1] === 'select' && isset($def['fields'][$field][3])) {
                $options = static::options($def['fields'][$field]);
                $rules[$field] .= '|'.Rule::in(array_map('strval', array_keys($options)));
                $messages["{$field}.in"] = mb_strtolower($def['fields'][$field][0]).' «:input» no existe. Use: '.static::choices($options).'.';
            }
        }

        foreach ($rows as $line => $cells) {
            $key = $unique ? mb_strtolower(trim((string) ($cells[array_search($unique, $import['columns'], true)] ?? ''))) : '';
            $model = $key !== '' ? ($existing[$key] ?? null) : null;

            $data = [];
            foreach ($import['columns'] as $header => $field) {
                $value = $cells[$header] ?? '';
                if ($value !== '') {
                    $data[$field] = static::option($def['fields'][$field], $value);
                } elseif ($model) {
                    // Al actualizar, la celda vacía deja el valor que ya tenía
                    $data[$field] = $model->getRawOriginal($field);
                } else {
                    $data[$field] = $import['defaults'][$field] ?? null;
                }
            }
            if ($model) {
                $data[$unique] = $model->{$unique};
            }

            if ($sequence && $data[$sequence] === null) {
                $data[$sequence] = ++$next;
            } elseif ($sequence && is_numeric($data[$sequence])) {
                $next = max($next, (int) $data[$sequence]);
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
                    $errors[] = "Fila {$line}: «{$data[$unique]}» está repetido en la fila {$seen[$key]}.";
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
