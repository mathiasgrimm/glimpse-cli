<?php

file_put_contents(getenv('WORKFLOW_CALLS'), json_encode([
    'arguments' => array_slice($argv, 1),
    'token' => getenv('GLIMPSE_TOKEN'),
    'directory' => getcwd(),
])."\n");

exit((int) getenv('WORKFLOW_STATUS'));
