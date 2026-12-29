<?php

namespace app\models;

use app\components\BaseModel;

/**
 * Pengaturan UI per pengguna: tema dan modul yang disembunyikan.
 *
 * Satu baris per user (`user_id` unik). Diakses hanya lewat endpoint `/me/settings`
 * sehingga user tidak bisa membaca/mengubah pengaturan user lain.
 */
class UserSetting extends BaseModel
{
    public static function tableName(): string
    {
        return 'user_settings';
    }

    public static function isSoftDelete(): bool
    {
        return false;
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }

        if (!$this->getAttribute('theme')) {
            $this->setAttribute('theme', 'ocean');
        }
        if ($this->getAttribute('hidden_modules') === null) {
            $this->setAttribute('hidden_modules', '[]');
        }
        if (static::supportsSidebarOrder() && $this->getAttribute('sidebar_order') === null) {
            $this->setAttribute('sidebar_order', '{}');
        }

        return true;
    }

    public static function supportsSidebarOrder(): bool
    {
        try {
            return static::getTableSchema()->getColumn('sidebar_order') !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function apiFields(): array
    {
        return ['id', 'user_id', 'theme', 'hidden_modules', 'sidebar_order', 'created_at', 'updated_at'];
    }

    public static function apiCasts(): array
    {
        return [
            'hidden_modules' => 'json',
            'sidebar_order' => 'json',
            'created_at' => 'iso',
            'updated_at' => 'iso',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'user_id' => ['required', 'integer'],
            'theme' => ['in:ocean,default,forest,ocean-dark,default-dark,forest-dark'],
            'hidden_modules' => ['string'],
            'sidebar_order' => ['string'],
        ];
    }
}
