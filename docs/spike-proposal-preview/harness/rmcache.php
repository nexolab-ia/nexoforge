<?php
// delete this post's cached CSS files (Divi API, delete_files=true) and its cached-assets meta
wp_set_current_user(1); ET_Core_PageResource::remove_static_resources((int)$args[0],'all',false,'all',false,true);
echo "ok\n";
