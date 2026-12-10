<?php
// Public: the owner's live changes (prices, statuses, shop areas, contact numbers) that the site lays over
// data/units.json and data/config.json. Empty object until the owner saves something from the dashboard.
require __DIR__ . '/_lib.php';
$live = read_json(data_dir() . '/live.json', null);
send($live ? ['units' => $live['units'] ?? new stdClass(), 'contact' => $live['contact'] ?? new stdClass(),
              'updated' => $live['updated'] ?? null] : new stdClass());
