<?php
foreach(['storage/framework/cache/data','storage/logs','storage/framework/views','storage/framework/sessions','bootstrap/cache'] as $path){
 if(!is_dir(__DIR__.'/'.$path))mkdir(__DIR__.'/'.$path,0775,true);
}
if(!file_exists(__DIR__.'/.env'))copy(__DIR__.(($argv[1]??'local')==='production'? '/.env.production.example':'/.env.example'), __DIR__.'/.env');
