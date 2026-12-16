<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 Server-side SVG pie charts (no JS library, no CDN - air-gapped servers OK).
 Each slice is a clickable link (dashboard drill-downs).
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');

/**
 * $data: array of array('label'=>.., 'value'=>.., 'href'=>.. or '', 'color'=>css color)
 * $opts: array('width'=>560, 'height'=>260, 'radius'=>100, 'title'=>..)
 */
function winget_svg_pie($data, $opts = array()) {
    $width  = isset($opts['width']) ? $opts['width'] : 640;
    $height = isset($opts['height']) ? $opts['height'] : 280;
    $radius = isset($opts['radius']) ? $opts['radius'] : 100;
    $cx = 130;
    $cy = 130;
    $palette = array('#5cb85c', '#d9534f', '#f0ad4e', '#5bc0de', '#8e44ad',
                     '#16a085', '#e67e22', '#2980b9', '#7f8c8d', '#c0392b');

    $total = 0;
    foreach ($data as $d) {
        $total += max(0, (float)$d['value']);
    }
    $legendX = $cx + $radius + 40;
    $legendY = 40;

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height
         . '" viewBox="0 0 ' . $width . ' ' . $height . '" style="font-family: sans-serif; font-size: 12px;">';

    if ($total <= 0) {
        $svg .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $radius . '" fill="#eeeeee" stroke="#cccccc"/>'
              . '<text x="' . $cx . '" y="' . $cy . '" text-anchor="middle">' . htmlspecialchars(winget_g(29160, 'No data')) . '</text>';
    } else {
        $start = -pi() / 2; // 12 o'clock
        $i = 0;
        foreach ($data as $d) {
            $value = max(0, (float)$d['value']);
            if ($value <= 0) {
                $i++;
                continue;
            }
            $angle = 2 * pi() * ($value / $total);
            $x1 = $cx + $radius * cos($start);
            $y1 = $cy + $radius * sin($start);
            $x2 = $cx + $radius * cos($start + $angle);
            $y2 = $cy + $radius * sin($start + $angle);
            $large = ($angle > pi()) ? 1 : 0;
            $color = isset($d['color']) && $d['color'] ? $d['color'] : $palette[$i % count($palette)];
            $pct = round(100 * $value / $total, 1);
            // mid angle for the label
            $mid = $start + $angle / 2;
            $lx = $cx + ($radius * 0.62) * cos($mid);
            $ly = $cy + ($radius * 0.62) * sin($mid);

            $path = 'M ' . $cx . ',' . $cy . ' L ' . $x1 . ',' . $y1
                  . ' A ' . $radius . ',' . $radius . ' 0 ' . $large . ' 1 ' . $x2 . ',' . $y2 . ' Z';
            $title = htmlspecialchars($d['label'] . ' : ' . (int)$value . ' (' . $pct . '%)');

            if (!empty($d['href'])) {
                $svg .= '<a href="' . htmlspecialchars($d['href']) . '" style="cursor:pointer;">';
            }
            $svg .= '<path d="' . $path . '" fill="' . $color . '" stroke="#ffffff" stroke-width="1">'
                  . '<title>' . $title . '</title></path>';
            if (!empty($d['href'])) {
                $svg .= '</a>';
            }
            $svg .= '<text x="' . $lx . '" y="' . $ly . '" text-anchor="middle" fill="#ffffff"'
                  . ' style="font-weight:bold;">' . (int)$value . '</text>';

            // legend entry
            $ly2 = $legendY + $i * 20;
            if (!empty($d['href'])) {
                $svg .= '<a href="' . htmlspecialchars($d['href']) . '">';
            }
            $svg .= '<rect x="' . $legendX . '" y="' . ($ly2 - 10) . '" width="12" height="12" fill="' . $color . '"/>'
                  . '<text x="' . ($legendX + 18) . '" y="' . $ly2 . '" fill="#333" style="text-decoration:underline;">'
                  . htmlspecialchars($d['label']) . ' (' . (int)$value . ')</text>';
            if (!empty($d['href'])) {
                $svg .= '</a>';
            }
            $start += $angle;
            $i++;
        }
    }
    $svg .= '</svg>';
    return $svg;
}
