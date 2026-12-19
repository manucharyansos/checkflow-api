<?php
// Local PHP server only. Document root must be public.
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
// Clean web addresses (/today, /issues …) also get the web app.
if(!preg_match('~^/(api|assets|up)(/|$)~',$path) && !is_file(__DIR__.'/public'.$path) && is_file(__DIR__.'/public/index.html')){
 header('Content-Type: text/html; charset=utf-8');
 readfile(__DIR__.'/public/index.html');
 return true;
}
if(preg_match('~^/assets/[a-zA-Z0-9_.-]+$~D',$path))return false;
require __DIR__.'/public/index.php';
