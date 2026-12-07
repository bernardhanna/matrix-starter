<?php

use StoutLogic\AcfBuilder\FieldsBuilder;

$staging_gate = new FieldsBuilder('staging_gate');

$staging_gate
    ->addTrueFalse('enable_staging_gate', [
        'label' => 'Password protect this site',
        'instructions' => 'Off on localhost and on Local sites (*.local, *.test). On for staging. Turn this off on the live site. Silktide asks for HTTP authentication. Username is matrix. Password is the field below.',
        'ui' => 1,
        'default_value' => 1,
    ])
    ->addText('staging_gate_password', [
        'label' => 'Site password',
        'instructions' => 'Silktide username is matrix. This is the password. Default is matrix.',
        'default_value' => 'matrix',
        'placeholder' => 'matrix',
    ]);

return $staging_gate;
