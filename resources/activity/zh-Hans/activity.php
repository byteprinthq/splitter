<?php

return [
    'server' => [
        'splitter' => [
            'create' => '用这台服务器的一部分创建了服务器 :name',
            'share' => '更改了 :names 的份额',
            'dissolve' => '删除了子服务器 :name',
        ],
    ],
    'admin' => [
        'splitter' => [
            'rules' => '更改了拆分服务器的规则',
            'book' => '按记录修复了已拆分的服务器 :name',
            'servers' => '采用了已拆分服务器 :name 的当前大小',
            'forget' => '移除了 :name 曾被拆分的记录',
        ],
    ],
];
