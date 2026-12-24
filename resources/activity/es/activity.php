<?php

return [
    'server' => [
        'splitter' => [
            'create' => 'Creó el servidor :name con una parte de este',
            'share' => 'Cambió el reparto de :names',
            'dissolve' => 'Borró la parte :name',
        ],
    ],
    'admin' => [
        'splitter' => [
            'rules' => 'Cambió las reglas para dividir servidores',
            'book' => 'Reparó el servidor dividido :name según el registro',
            'servers' => 'Adoptó los tamaños actuales del servidor dividido :name',
            'forget' => 'Hizo olvidar que :name estaba dividido',
        ],
    ],
];
