<?php

declare(strict_types=1);

// php mghtool/index.php で実行する CLI の入口。
require __DIR__ . '/cli.php';

exit(MergeHtml\Tool\cli($argv));
