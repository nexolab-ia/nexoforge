<?php
// args: status (draft|private) -> creates hidden clone of 1147 with proposal markup, prints id and counts
require '/spk/lib.php';
wp_set_current_user(25); // spk-editor creates the clone (edit_posts on pages)
$src = get_post(1147);
$before = (int)$GLOBALS['wpdb']->get_var("select count(*) from {$GLOBALS['wpdb']->posts}");
$id = wp_insert_post(wp_slash(array('post_type'=>$src->post_type,'post_status'=>$args[0],'post_title'=>$src->post_title.' (proposal preview)','post_content'=>spk_markup(spk_tree_proposal()),'post_parent'=>$src->post_parent,'menu_order'=>$src->menu_order,'comment_status'=>'closed','ping_status'=>'closed')), true);
foreach (get_post_meta(1147) as $k=>$vals) {
	if (strpos($k,'_et_pb_')===0 || $k==='_wp_page_template') foreach ($vals as $v) add_post_meta($id,$k,wp_slash($v));
}
$after = (int)$GLOBALS['wpdb']->get_var("select count(*) from {$GLOBALS['wpdb']->posts}");
$revs = $GLOBALS['wpdb']->get_col("select concat(ID,':',post_type,':',post_status,':',post_name) from {$GLOBALS['wpdb']->posts} where post_parent=$id");
echo json_encode(array('id'=>$id,'status'=>get_post_status($id),'slug'=>get_post_field('post_name',$id),'posts_rows_added'=>$after-$before,'children'=>$revs,'permalink'=>get_permalink($id),'preview_link'=>get_preview_post_link($id)))."\n";
