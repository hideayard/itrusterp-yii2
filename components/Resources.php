<?php

namespace app\components;

use Yii;

class Resources
{
    private static ?array $registry = null;

    public static function all(): array
    {
        if (self::$registry === null) {
            self::$registry = self::normalize(require Yii::getAlias('@app/config/resources.php'));
        }

        return self::$registry;
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * Lengkapi setiap resource dengan info soft delete dari modelnya.
     *
     * Dengan ini `'soft' => true` tidak perlu ditulis manual: cukup tabel punya
     * kolom `deleted_at`, route restore/force-delete otomatis aktif.
     *
     * `'soft' => false` yang tertulis eksplisit di config TIDAK mematikan fitur —
     * nilai itu berasal dari masa sebelum kolom ditambahkan. Deteksi model
     * diutamakan; untuk benar-benar menonaktifkan, override `isSoftDelete()`
     * pada model menjadi `false`.
     */
    private static function normalize(array $registry): array
    {
        foreach ($registry as $key => $cfg) {
            if (!isset($cfg['model']) || !is_string($cfg['model'])) {
                continue;
            }

            $modelClass = $cfg['model'];
            if (!class_exists($modelClass) || !is_subclass_of($modelClass, BaseModel::class)) {
                continue;
            }

            try {
                $detected = $modelClass::isSoftDelete();
            } catch (\Throwable $e) {
                $detected = false;
            }

            $registry[$key]['soft'] = $detected || !empty($cfg['soft']);
        }

        return $registry;
    }
}
