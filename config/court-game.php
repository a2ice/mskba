<?php

// The performance experiment defaults on in staging only; production can opt in explicitly.
$localExperiment = (bool) env('COURT_GAME_LOCAL_EXPERIMENT', env('APP_ENV') === 'staging');

return [
    'local_experiment' => $localExperiment,
    'network_enabled' => !$localExperiment && (bool) env('COURT_GAME_NETWORK_ENABLED', false),
];
