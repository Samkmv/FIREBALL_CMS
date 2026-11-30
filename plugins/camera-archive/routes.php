<?php

use Fireball\CameraArchive\ArchiveController;
use Fireball\CameraArchive\AdminController;

/** @var \FBL\Router $router */

$router->get('/admin/camera-archive', [AdminController::class, 'index'])->middleware(['auth', 'admin']);
$router->get('/admin/camera-archive/(?P<section>cameras)', [AdminController::class, 'index'])->middleware(['auth', 'admin']);
$router->get('/admin/camera-archive/(?P<section>recorders|cameras)/(?P<id>new|[1-9][0-9]{0,9})', [AdminController::class, 'editor'])->middleware(['auth', 'admin']);
$router->get('/admin/camera-archive/settings', [AdminController::class, 'settings'])->middleware(['auth', 'admin']);
$router->post('/admin/camera-archive/(?P<action>recorder|channel|gateway|test)', [AdminController::class, 'save'])->middleware(['auth', 'admin']);

$router->get('/profile/camera-archive', [ArchiveController::class, 'index'])->middleware(['auth']);
$router->add(
    '/profile/camera-archive/(?P<action>play|download)/(?P<camera>[1-9][0-9]{0,9})/(?P<clip>[1-9][0-9]{0,9}-[1-9][0-9]{0,9})\.mp4',
    [ArchiveController::class, 'media'],
    ['GET', 'HEAD']
)->middleware(['auth']);

$windowRoute = '/profile/camera-archive/window/(?P<action>%s)/(?P<camera>[1-9][0-9]{0,9})/(?P<clip>[1-9][0-9]{0,9}-[1-9][0-9]{0,9})';
$router->post(sprintf($windowRoute, 'prepare'), [ArchiveController::class, 'window'])->middleware(['auth']);
$router->get(sprintf($windowRoute, 'status'), [ArchiveController::class, 'window'])->middleware(['auth']);
$router->add(sprintf($windowRoute, 'play|download') . '\\.mp4', [ArchiveController::class, 'window'], ['GET', 'HEAD'])->middleware(['auth']);

$router->get('/plugins/camera-archive/assets/(?P<file>archive\.css|archive\.js|admin\.js)', static function (): never {
    $file = get_route_param('file');
    header('Content-Type: ' . ($file === 'archive.css' ? 'text/css' : 'application/javascript') . '; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=3600');
    readfile(__DIR__ . '/assets/' . $file);
    exit;
});
