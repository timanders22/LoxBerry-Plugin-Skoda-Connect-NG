<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Skoda Connect',
    'bibliothek' => 'html/sk_lib.php',
    'lage' => 'sk_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('skoda.json' => '.backup.skoda.json', 'zugang.json' => '.backup.zugang.json'),
    'vorher' => function () { sk_nur_lesen(true); },
);
