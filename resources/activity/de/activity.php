<?php

return [
    'server' => [
        'splitter' => [
            'create' => 'Hat aus einem Teil dieses Servers den Server :name gemacht',
            'share' => 'Hat die Anteile von :names geändert',
            'dissolve' => 'Hat den Teil :name gelöscht',
        ],
    ],
    'admin' => [
        'splitter' => [
            'rules' => 'Hat die Regeln für das Aufteilen von Servern geändert',
            'book' => 'Hat den aufgeteilten Server :name nach dem Buch repariert',
            'servers' => 'Hat die jetzigen Größen des aufgeteilten Servers :name übernommen',
            'forget' => 'Hat vergessen lassen, dass :name aufgeteilt war',
        ],
    ],
];
