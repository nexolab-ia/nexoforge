<?php
// wp eval-file cookie.php <login> [nonce_action] -> COOKIE=<name>=<value>, NONCE=<nonce for action in that same session>
$login = $args[0]; $action = $args[1] ?? '';
$u = get_user_by('login',$login);
$tok = WP_Session_Tokens::get_instance($u->ID)->create(time()+3600);
$c = wp_generate_auth_cookie($u->ID, time()+3600, 'logged_in', $tok);
$_COOKIE[LOGGED_IN_COOKIE] = $c;
wp_set_current_user($u->ID);
echo "COOKIE=".LOGGED_IN_COOKIE."=".$c."\n";
if ($action) echo "NONCE=".wp_create_nonce($action)."\n";
