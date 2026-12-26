<?php

declare(strict_types=1);

require __DIR__.'/ReadWorkspace.php';
$workspace = (new FlexCMS\Release\ReadWorkspace)->read(__DIR__.'/../../profiles/workspace.json');
echo json_encode($workspace->roots, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n";
