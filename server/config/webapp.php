<?php

return [
    // Built old web UI SPA entry point, served by Laravel for /web and
    // /web/* (see routes/web.php). The deploy build copies the src/web
    // build (vite base /webapp/) into public/webapp/. A relative path
    // resolves under public/; tests override this with an absolute temp
    // fixture path.
    'index_path' => env('WEBAPP_INDEX_PATH', 'webapp/index.html'),
];
