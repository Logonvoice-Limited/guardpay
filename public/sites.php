<?php
require __DIR__ . '/../src/bootstrap.php';
named_rate_page('sites', 'Sites', 'site',
    'A site is a place guards are posted. An optional site rate overrides the role rate and the company default for guards marked at that site.');
