<?php

declare(strict_types=1);
use FlexCMS\Release\ReadWorkspace;

require __DIR__.'/ReadWorkspace.php';
$workspace = (new ReadWorkspace)->read(__DIR__.'/../../profiles/workspace.json');
echo json_encode($workspace->roots, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
