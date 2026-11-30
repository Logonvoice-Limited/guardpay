<?php
require __DIR__ . '/../src/bootstrap.php';
named_rate_page('tasks', 'Tasks', 'task',
    'A task is the duty type for a day, for example Gate, Patrol or Escort. An optional task rate overrides the site, role and company default.');
