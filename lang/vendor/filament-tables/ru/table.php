<?php

// Lines of Filament 5.12 that its own Russian dictionary does not have yet (update of 2026-12-30).
return [
    'column_manager' => [
        'position' => 'Место :position из :count.',
        'position_in_group' => 'Место :position из :count в группе «:group».',
        'reordered' => 'Столбец «:column»: теперь место :position из :count.',
        'reordered_deferred' => 'Столбец «:column»: теперь место :position из :count. Чтобы сохранить, примените столбцы.',
        'reordered_in_group' => 'Столбец «:column»: теперь место :position из :count в группе «:group».',
        'reordered_in_group_deferred' => 'Столбец «:column»: теперь место :position из :count в группе «:group». Чтобы сохранить, примените столбцы.',
        'actions' => ['move_up' => ['label' => 'Столбец «:column» выше'], 'move_down' => ['label' => 'Столбец «:column» ниже']],
    ],
    'columns' => ['editable' => [
        'saving' => 'Сохраняю...',
        'saved' => 'Сохранено.',
        'failure' => 'Нет подтверждения, что изменение сохранено. Обновите страницу, прежде чем пробовать снова.',
        'unavailable' => 'Эту запись больше нельзя изменить.',
    ]],
    'actions' => ['move_record_up' => ['label' => 'Поднять: :label'], 'move_record_down' => ['label' => 'Опустить: :label']],
    'reordering' => ['position' => ':label, место :position из :count.', 'moved' => ':label: теперь место :position из :count.'],
];
