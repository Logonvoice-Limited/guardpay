<?php
require __DIR__ . '/../src/bootstrap.php';
named_rate_page('roles', 'Roles', 'role',
    'A role is a job grade, for example Guard or Senior Guard. An optional role rate overrides the company default.');
