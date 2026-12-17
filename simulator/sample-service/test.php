<?php

require __DIR__.'/pool.php';

$max = checkout_pool_max_connections();
if ($max < 20) {
    fwrite(STDERR, "FAIL: checkout_pool_max_connections() returned {$max}, expected >= 20\n");
    exit(1);
}

echo "PASS: checkout_pool_max_connections() = {$max}\n";
exit(0);
