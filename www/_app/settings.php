<?php
declare(strict_types=1);

namespace Iidx;

const OVERLAY_MODES = [
    '1p' => '1P SIDE', '2p' => '2P SIDE', 'dp' => 'DOUBLE PLAY',
    'waiting' => 'WAITING PLAYERS', 'all' => 'まとめて表示',
];

function settingFields(): array
{
    return [
        'font' => ['フォント', 'system-ui, sans-serif', '/^[\p{L}\p{N} _.,\x22\x27-]{1,120}$/uD'],
        'size' => ['文字サイズ (px)', '40', [8, 240]],
        'color' => ['文字色', '#ffffff', '/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/iD'],
        'weight' => ['文字の太さ', '750', [100, 900]],
        'align' => ['文字揃え', '', ['left' => '左', 'center' => '中央', 'right' => '右']],
        'stroke' => ['縁取りの幅 (px)', '0', [0, 12]],
        'strokeColor' => ['縁取りの色', '#000000', '/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/iD'],
        'shadow' => ['ドロップシャドウ', '0 2px 6px #000', '/^(?:none|(?:-?[0-9]{1,3}px|0) (?:-?[0-9]{1,3}px|0) (?:[0-9]{1,3}px|0) #(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8}))$/iD'],
        'gap' => ['待機者名の間隔 (px)', '12', [0, 160]],
        'labels' => ['ラベル', '', ['off' => '非表示', 'on' => '表示']],
        'fade' => ['フェード時間 (ms)', '180', [0, 2000]],
        'layout' => ['待機者の並び', '', ['column' => '縦並び', 'row' => '横並び（ / 区切り）']],
    ];
}

function settingsFrom(array $input, bool $strict = false): array
{
    $settings = [];
    foreach (settingFields() as $key => [$label, , $rule]) {
        $value = $input[$key] ?? '';
        if ($value === '') {
            continue;
        }
        $valid = false;
        if (is_string($value) && strlen($value) <= 480) {
            $value = trim($value);
            if (is_string($rule)) {
                $valid = preg_match($rule, $value) === 1;
            } elseif (array_is_list($rule)) {
                $valid = preg_match('/^[0-9]{1,4}$/D', $value) === 1
                    && (int) $value >= $rule[0] && (int) $value <= $rule[1];
                if ($valid) {
                    $value = (string) (int) $value;
                }
            } else {
                $valid = isset($rule[$value]);
            }
        }
        if ($valid) {
            $settings[$key] = $value;
        } elseif ($strict) {
            throw new RequestError(422, $label . 'の入力形式を確認してください。');
        }
    }
    return $settings;
}
