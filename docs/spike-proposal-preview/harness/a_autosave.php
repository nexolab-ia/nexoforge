<?php
// args: login post_id
require '/spk/lib.php'; require_once ABSPATH.'wp-admin/includes/post.php';
$u = get_user_by('login',$args[0]); wp_set_current_user($u->ID);
$pid=(int)$args[1]; $p=get_post($pid);
$md = spk_markup(spk_tree_proposal());
$r = wp_create_post_autosave(wp_slash(array('post_ID'=>$pid,'post_type'=>$p->post_type,'post_title'=>$p->post_title,'post_content'=>$md,'post_excerpt'=>$p->post_excerpt)));
echo "autosave id: "; var_export($r); echo "\n";
$a = wp_get_post_autosave($pid,$u->ID); echo "autosave row: ".json_encode(array('id'=>$a->ID,'author'=>$a->post_author,'name'=>$a->post_name,'status'=>$a->post_status,'type'=>$a->post_type,'parent'=>$a->post_parent))."\n";
echo "live content unchanged: ".var_export(get_post($pid)->post_content !== $md,true)."\n";
