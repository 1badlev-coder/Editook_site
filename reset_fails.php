<?php
$dir = sys_get_temp_dir();
echo "Временная папка PHP: $dir<br>";
$n = 0;
foreach (glob($dir . '/structura_*.json') ?: [] as $f) {
    echo (@unlink($f) ? 'Удалён: ' : 'Не удалось удалить: ') . htmlspecialchars($f) . '<br>';
    $n++;
}
echo $n ? 'Готово.' : 'Файлов счётчика нет.';