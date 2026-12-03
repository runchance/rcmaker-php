<?php

// Only the desktop binary uses these window options. CLI packages ignore them.
// The app may also be selected with 'desktop' => true inside config/app.php.
return [
    'app' => null, // null: first marked static app, otherwise first registered static app
    'title' => 'rcmaker Desktop',
    'width' => 1280,
    'height' => 800,
    'resizable' => true,
    'maximizable' => true,
    'minimizable' => true,
    'tray' => false,
    'close_action' => 'exit',
    'show_on_ready' => true, // Windows: keep the window hidden until the first page finishes loading
    'icon' => null, // Linux/macOS: overridden by the build's icon choice; null uses the bundled mascot
];
