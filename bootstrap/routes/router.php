<?php
use redirect\Redirect;
use response\Response;

global $loader;
global $defaultRouters;
global $routerManager;
global $eventDispatcher;

$routerManager->addEventDispatcher($eventDispatcher);

foreach ($loader->routers as $router) {
    $routerManager->loadRouters($router->getRouters());
}

foreach ($defaultRouters as $route) {
    $routerManager->addRouter($route);
}

if (PHP_SAPI === 'cli')
    return $routerManager;

// HEAD runs the normal route pipeline and sends headers, but never a body.
$request = (new \router\http\GlobalsRequestProvider())->current();
if ($request->method() === 'HEAD') {
    ob_start(static fn(string $body): string => '');
}

if (empty($loader->routers) && $request->path() === '/' && in_array($request->method(), ['GET', 'HEAD'], true)) {
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>AWT Framework</title><style>body{font-family:system-ui,sans-serif;max-width:560px;margin:12vh auto;padding:0 24px;color:#1b1f23;line-height:1.5}h1{font-size:1.5rem;margin:0 0 .5rem}code{background:#f3f4f6;padding:2px 6px;border-radius:4px}</style></head><body><h1>Framework installed</h1><p>AWT Framework is ready. Install a package to handle routes on <code>/</code>, for example with <code>php awt package:install &lt;zip-or-url&gt;</code>.</p></body></html>';
    exit();
}

$page = $routerManager->startRouter($request);

try {
    if ($page instanceof Redirect) {
        $redirect = $page->getRedirectTo();
        header("Location: $redirect");
        exit();
    }

    if($page instanceof Response) {
        $page->send();
        exit();
    }

    $doc = $page->render();
} catch (\Throwable $e) {
    http_response_code(500);
    $message = (defined('DEBUG') && DEBUG) ? $e->getMessage() : 'Internal error.';
    die("Internal error: " . $message);
}

echo $doc;

$redirect = new Redirect();
$redirect->setLast();

return $routerManager;
