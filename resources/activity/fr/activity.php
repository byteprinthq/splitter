<?php

return [
    'server' => [
        'splitter' => [
            'create' => 'A créé le serveur :name à partir d’une partie de celui-ci',
            'share' => 'A modifié les parts de :names',
            'dissolve' => 'A supprimé la partie :name',
        ],
    ],
    'admin' => [
        'splitter' => [
            'rules' => 'A modifié les règles de partage des serveurs',
            'book' => 'A réparé le serveur partagé :name d’après le registre',
            'servers' => 'A repris les tailles actuelles du serveur partagé :name',
            'forget' => 'A fait oublier que :name était partagé',
        ],
    ],
];
