<?php
declare(strict_types=1);

return [
    'type'  => 'stat',
    'label' => 'Stat / KPI',
    'icon'  => 'hash',
    'group' => 'Metrics',
    'defaults' => ['width' => 1, 'height' => 1, 'config' => ['sql' => '', 'subtitle' => '', 'color' => 'primary']],
    'fields' => [
        ['key' => 'sql', 'label' => 'SQL query', 'kind' => 'sql', 'required' => true, 'help' => 'Return one row with a "value" column (or any single column).'],
        ['key' => 'subtitle', 'label' => 'Subtitle', 'kind' => 'text'],
        ['key' => 'color', 'label' => 'Tone', 'kind' => 'select', 'options' => ['primary', 'success', 'warning', 'error', 'info']],
        ['key' => 'warn_at', 'label' => 'Warn at (≥)', 'kind' => 'number', 'help' => 'Value that turns the number amber.'],
        ['key' => 'error_at', 'label' => 'Error at (≥)', 'kind' => 'number', 'help' => 'Value that turns the number red.'],
        ['key' => 'link_module', 'label' => 'Drill-down form code', 'kind' => 'text'],
        ['key' => 'link_mode', 'label' => 'Open drill-down as', 'kind' => 'select', 'options' => ['inline', 'popup']],
        ['key' => 'link_params', 'label' => 'Drill-down options', 'kind' => 'text', 'help' => 'e.g. view=failed, passed to the drill-down form.'],
        ['key' => 'link_label', 'label' => 'Link text', 'kind' => 'text', 'help' => 'Defaults to "View records".'],
        ['key' => 'prefix', 'label' => 'Unit before the number', 'kind' => 'text', 'help' => 'e.g. FJD'],
        ['key' => 'suffix', 'label' => 'Unit after the number', 'kind' => 'text', 'help' => 'e.g. % or kg'],
        ['key' => 'decimals', 'label' => 'Decimals', 'kind' => 'number'],
        ['key' => 'prev_sql', 'label' => 'Previous period SQL', 'kind' => 'sql', 'help' => 'Optional: one value for the earlier period. Shows the change as a chip.'],
        ['key' => 'good_when', 'label' => 'Change is good when', 'kind' => 'select', 'options' => ['up', 'down']],
        ['key' => 'delta_label', 'label' => 'Change caption', 'kind' => 'text'],
        ['key' => 'link_url', 'label' => 'Or drill-down URL', 'kind' => 'url'],
    ],
    'render' => static function (array $widget, array $cfg, array $ctx): string {
        $R = 'NuWidgetRegistry';
        $sql = trim((string)($cfg['sql'] ?? ''));
        if ($sql === '') return $R::emptyHint('Not configured yet.');
        $val = (float)$R::firstValue(NuWidgetSql::run($ctx['db'], $sql, $ctx['userId'], $ctx['role']));

        $hasGate = (isset($cfg['warn_at']) && $cfg['warn_at'] !== '') || (isset($cfg['error_at']) && $cfg['error_at'] !== '');
        $state = '';
        if (isset($cfg['error_at']) && $cfg['error_at'] !== '' && $val >= (float)$cfg['error_at']) $state = ' is-error';
        elseif (isset($cfg['warn_at']) && $cfg['warn_at'] !== '' && $val >= (float)$cfg['warn_at']) $state = ' is-warn';

        $tones = ['primary', 'success', 'warning', 'error', 'info'];
        $color = (string)($cfg['color'] ?? 'primary');
        $tone  = in_array($color, $tones, true) ? $color : 'primary';
        $sub   = trim((string)($cfg['subtitle'] ?? ''));
        $dec   = max(0, min(4, (int)($cfg['decimals'] ?? 0)));
        $pre   = trim((string)($cfg['prefix'] ?? ''));
        $suf   = trim((string)($cfg['suffix'] ?? ''));

        // change versus the previous period: an optional second query returning the earlier figure
        $delta = '';
        $prevSql = trim((string)($cfg['prev_sql'] ?? ''));
        if ($prevSql !== '') {
            try {
                $prev = (float)$R::firstValue(NuWidgetSql::run($ctx['db'], $prevSql, $ctx['userId'], $ctx['role']));
                $label = trim((string)($cfg['delta_label'] ?? '')) ?: 'vs previous period';
                $goodWhen = ($cfg['good_when'] ?? 'up') === 'down' ? 'down' : 'up';
                if ($prev == 0.0 && $val == 0.0) {
                    $text = 'No change'; $dir = 'flat'; $good = 'neutral';
                } elseif ($prev == 0.0) {
                    $text = 'New'; $dir = 'up'; $good = $goodWhen === 'up' ? 'good' : 'bad';
                } else {
                    $pct = (int)round(($val - $prev) / abs($prev) * 100);
                    $dir = $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat');
                    $text = $pct === 0 ? 'No change' : ($pct > 0 ? '▲ ' : '▼ ') . abs($pct) . '%';
                    $good = $dir === 'flat' ? 'neutral' : ($dir === $goodWhen ? 'good' : 'bad');
                }
                $delta = '<span class="nu-wg-delta is-' . $dir . ' is-' . $good . '">' . $R::esc($text) . ' <span>' . $R::esc($label) . '</span></span>';
            } catch (Throwable $e) {
                $delta = '';
            }
        }
        $status = '';
        if ($hasGate) {
            [$cls, $txt] = $state === ' is-error' ? ['bad', 'Action needed'] : ($state === ' is-warn' ? ['warn', 'Needs attention'] : ['good', 'All clear']);
            $status = '<span class="nu-wg-pill is-' . $cls . '">' . $txt . '</span>';
        }

        $attrs = $R::linkAttrs(['module' => $cfg['link_module'] ?? '', 'mode' => $cfg['link_mode'] ?? 'inline', 'params' => $cfg['link_params'] ?? '', 'url' => $cfg['link_url'] ?? '']);
        $cta = '';
        if ($attrs !== '') {
            $tag = str_starts_with($attrs, 'href=') ? 'a' : 'button type="button"';
            $end = $tag === 'a' ? 'a' : 'button';
            $text = trim((string)($cfg['link_label'] ?? '')) ?: 'View records';
            $cta = '<' . $tag . ' class="nu-wg-stat-cta" ' . $attrs . '>' . $R::esc($text)
                 . ' <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg></' . $end . '>';
        }
        $meta = ($status !== '' || $delta !== '') ? '<div class="nu-wg-stat-meta">' . $status . $delta . '</div>' : '';
        return '<div class="nu-wg-stat tone-' . $tone . $state . ($cta !== '' ? ' is-link' : '') . '">'
             . '<div class="nu-wg-stat-value">' . ($pre !== '' ? '<span class="nu-wg-stat-unit">' . $R::esc($pre) . '</span>' : '') . number_format($val, $dec)
             . ($suf !== '' ? '<span class="nu-wg-stat-unit is-suffix">' . $R::esc($suf) . '</span>' : '') . '</div>'
             . ($sub !== '' ? '<div class="nu-wg-stat-sub">' . $R::esc($sub) . '</div>' : '')
             . $meta . $cta . '</div>';
    },
];
