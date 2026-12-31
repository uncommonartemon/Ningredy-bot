<?php

// Lines of Filament 5.12 that its own Russian dictionary does not have yet (update of 2026-12-30).
$position = ':label, место :position из :count';
$moved = ':label: теперь место :position из :count';

return [
    'builder' => ['reordering' => ['item' => 'Блок', 'position' => $position, 'moved' => $moved]],
    'file_upload' => ['placeholder' => 'Файлов нет'],
    'key_value' => [
        'actions' => ['move_down' => ['label' => 'Переместить вниз'], 'move_up' => ['label' => 'Переместить вверх']],
        'reordering' => ['row' => 'Строка', 'position' => $position, 'moved' => $moved],
    ],
    'repeater' => ['reordering' => ['item' => 'Строка', 'position' => $position, 'moved' => $moved]],
    'select' => [
        'error_message' => 'Не удалось загрузить варианты. Попробуйте ещё раз.',
        'required_description' => 'Выберите вариант.',
    ],
];
