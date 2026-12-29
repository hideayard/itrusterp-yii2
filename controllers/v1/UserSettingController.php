<?php

namespace app\controllers\v1;

use Yii;
use yii\web\UnauthorizedHttpException;
use app\components\ApiController;
use app\components\ValidationException;
use app\models\UserSetting;

/**
 * Pengaturan per pengguna (tema & modul tersembunyi).
 *
 *   GET  /me/settings   → pengaturan user yang sedang login
 *   PUT  /me/settings   → perbarui sebagian/keseluruhan (theme, hidden_modules)
 *
 * Hanya butuh autentikasi; user_id selalu diambil dari token, bukan dari body,
 * sehingga pengguna tidak dapat mengubah pengaturan user lain.
 */
class UserSettingController extends ApiController
{
    /** Palet warna + mode gelap (suffix -dark), mis. 'ocean', 'forest-dark'. */
    private const THEMES = [
        'ocean', 'default', 'forest',
        'ocean-dark', 'default-dark', 'forest-dark',
    ];

    protected function verbs(): array
    {
        return [
            'show' => ['GET'],
            'update' => ['PUT', 'PATCH', 'POST'],
        ];
    }

    public function actionShow()
    {
        $userId = $this->currentUserId();
        $row = UserSetting::find()->where(['user_id' => $userId])->one();

        if ($row === null) {
            return [
                'data' => [
                    'user_id' => $userId,
                    'theme' => 'ocean',
                    'hidden_modules' => [],
                    'sidebar_order' => ['groups' => [], 'items' => [], 'hidden_items' => []],
                ],
            ];
        }

        $data = $row->toArray();
        $data['theme'] = $this->normalizeTheme($data['theme'] ?? null);
        $data['sidebar_order'] = $this->normalizeStoredOrder($data['sidebar_order'] ?? null);

        return ['data' => $data];
    }

    public function actionUpdate()
    {
        $userId = $this->currentUserId();
        $body = Yii::$app->request->getBodyParams();
        if (!is_array($body)) {
            $body = [];
        }

        $row = UserSetting::find()->where(['user_id' => $userId])->one();
        if ($row === null) {
            $row = new UserSetting();
            $row->user_id = $userId;
            $row->theme = 'ocean';
            $row->hidden_modules = '[]';
        }

        if (array_key_exists('theme', $body)) {
            $raw = strtolower(trim((string) $body['theme']));
            // Nilai lama mode-only dipetakan ke palet default.
            if ($raw === 'light') {
                $raw = 'ocean';
            } elseif ($raw === 'dark') {
                $raw = 'ocean-dark';
            }
            if (!in_array($raw, self::THEMES, true)) {
                throw new ValidationException(['theme' => ['Tema tidak dikenal.']]);
            }
            $row->theme = $raw;
        }

        if (array_key_exists('hidden_modules', $body)) {
            $raw = $body['hidden_modules'];

            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                $raw = is_array($decoded) ? $decoded : array_map('trim', explode(',', $raw));
            }

            if (!is_array($raw)) {
                throw new ValidationException(['hidden_modules' => ['Format modul tidak valid.']]);
            }

            $modules = [];
            foreach ($raw as $value) {
                $key = trim((string) $value);
                if ($key !== '' && strlen($key) <= 64) {
                    $modules[] = $key;
                }
            }

            $modules = array_values(array_unique($modules));
            $row->hidden_modules = json_encode($modules, JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('sidebar_order', $body)) {
            if (!UserSetting::supportsSidebarOrder()) {
                throw new ValidationException(['sidebar_order' => ['Jalankan migrate-user-sidebar-order.sql di database dulu.']]);
            }
            $raw = $body['sidebar_order'];
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                $raw = is_array($decoded) ? $decoded : null;
            }
            if (!is_array($raw)) {
                throw new ValidationException(['sidebar_order' => ['Format urutan sidebar tidak valid.']]);
            }

            $groups = [];
            foreach ((array) ($raw['groups'] ?? []) as $group) {
                if (!is_string($group)) {
                    continue;
                }
                $key = trim($group);
                if ($key !== '' && strlen($key) <= 64) {
                    $groups[] = $key;
                }
            }
            $groups = array_values(array_unique($groups));

            $itemsOut = [];
            $itemsRaw = $raw['items'] ?? [];
            if (is_array($itemsRaw)) {
                foreach ($itemsRaw as $groupKey => $hrefs) {
                    if (!is_string($groupKey) || $groupKey === '' || strlen($groupKey) > 64 || !is_array($hrefs)) {
                        continue;
                    }
                    $clean = [];
                    foreach ($hrefs as $href) {
                        if (!is_string($href)) {
                            continue;
                        }
                        $value = trim($href);
                        if ($value !== '' && strlen($value) <= 160) {
                            $clean[] = $value;
                        }
                    }
                    $clean = array_values(array_unique($clean));
                    if ($clean !== []) {
                        $itemsOut[$groupKey] = $clean;
                    }
                }
            }

            $hiddenItems = [];
            $hiddenRaw = $raw['hidden_items'] ?? [];
            if (is_array($hiddenRaw)) {
                foreach ($hiddenRaw as $groupKey => $hrefs) {
                    if (!is_string($groupKey) || $groupKey === '' || strlen($groupKey) > 64 || !is_array($hrefs)) {
                        continue;
                    }
                    $clean = [];
                    foreach ($hrefs as $href) {
                        if (!is_string($href)) {
                            continue;
                        }
                        $value = trim($href);
                        if ($value !== '' && strlen($value) <= 160) {
                            $clean[] = $value;
                        }
                    }
                    $clean = array_values(array_unique($clean));
                    if ($clean !== []) {
                        $hiddenItems[$groupKey] = $clean;
                    }
                }
            }

            $row->sidebar_order = json_encode(
                ['groups' => $groups, 'items' => $itemsOut, 'hidden_items' => $hiddenItems],
                JSON_UNESCAPED_UNICODE
            );
        }

        if (!$row->save()) {
            throw new ValidationException($row->getErrors());
        }

        $data = $row->toArray();
        $data['sidebar_order'] = $this->normalizeStoredOrder($data['sidebar_order'] ?? null);

        return ['data' => $data, 'message' => 'Pengaturan disimpan.'];
    }

    private function normalizeStoredOrder($raw): array
    {
        $empty = ['groups' => [], 'items' => [], 'hidden_items' => []];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($raw)) {
            return $empty;
        }

        $groups = [];
        foreach ((array) ($raw['groups'] ?? []) as $value) {
            if (is_string($value)) {
                $key = trim($value);
                if ($key !== '') {
                    $groups[] = $key;
                }
            }
        }

        $cleanMap = static function ($source): array {
            $out = [];
            if (!is_array($source)) {
                return $out;
            }
            foreach ($source as $groupKey => $hrefs) {
                if (!is_string($groupKey) || !is_array($hrefs)) {
                    continue;
                }
                $clean = [];
                foreach ($hrefs as $href) {
                    if (is_string($href) && trim($href) !== '') {
                        $clean[] = trim($href);
                    }
                }
                if ($clean !== []) {
                    $out[$groupKey] = array_values(array_unique($clean));
                }
            }
            return $out;
        };

        return [
            'groups' => array_values(array_unique($groups)),
            'items' => $cleanMap($raw['items'] ?? []),
            'hidden_items' => $cleanMap($raw['hidden_items'] ?? []),
        ];
    }

    private function normalizeTheme($value): string
    {
        $raw = strtolower(trim((string) ($value ?? '')));
        if ($raw === 'light') {
            return 'ocean';
        }
        if ($raw === 'dark') {
            return 'ocean-dark';
        }

        return in_array($raw, self::THEMES, true) ? $raw : 'ocean';
    }

    private function currentUserId(): int
    {
        $id = (int) (Yii::$app->access->currentUserId() ?? 0);
        if ($id <= 0) {
            throw new UnauthorizedHttpException('Unauthenticated.');
        }

        return $id;
    }
}
