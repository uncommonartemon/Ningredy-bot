<?php

// The search above every page stands with its own icon and key; every list has a search box too (decision of 2026-12-02).
// It says what it takes: the number of a row, words, a code (decision of 2026-12-30).
// The other lines Filament 5.12 has in English only (update of 2026-12-30).
return [
    'field' => [
        'placeholder' => '№, название, код',
        'instructions' => 'Стрелка вниз открывает результаты, стрелки вверх и вниз переходят между ними, Tab - к действиям результата. Escape закрывает результаты.',
    ],
    'results_label' => 'Результаты поиска по админке',
    'results_count' => 'Показан :count результат.|Показано :count результата.|Показано :count результатов.',
    'loading_message' => 'Поиск...',
    'failure_message' => 'Поиск не завершился. Обновите страницу и попробуйте снова.',
];
