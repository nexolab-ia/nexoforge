<?php
function spk_tree_base() {
	$t = fn($c)=>array('name'=>'divi/text','attrs'=>array('content'=>array('innerContent'=>array('desktop'=>array('value'=>$c)))),'children'=>array());
	$btn = fn($l,$u)=>array('name'=>'divi/button','attrs'=>array('button'=>array('innerContent'=>array('desktop'=>array('value'=>array('text'=>$l,'linkUrl'=>$u))))),'children'=>array());
	$col = fn($kids)=>array('name'=>'divi/column','attrs'=>array('module'=>array('advanced'=>array('type'=>array('desktop'=>array('value'=>'4_4'))))),'children'=>$kids);
	$row = fn($kids)=>array('name'=>'divi/row','attrs'=>array('module'=>array('advanced'=>array('columnStructure'=>array('desktop'=>array('value'=>'4_4'))))),'children'=>$kids);
	$sec = fn($kids,$bg='#ffffff')=>array('name'=>'divi/section','attrs'=>array('module'=>array('decoration'=>array('background'=>array('desktop'=>array('value'=>array('color'=>$bg)))))),'children'=>$kids);
	return array(
		$sec(array($row(array($col(array($t('<h2>SPKMARK Hero title</h2>'),$t('<p>Intro paragraph</p>'))))))),
		$sec(array($row(array($col(array($t('<p>Second section text</p>'),$btn('Comprar','https://example.com/buy'))))) ),'#eeeeee'),
	);
}

function spk_tree_proposal() {
	$t = spk_tree_base();
	// text change
	$t[0]['children'][0]['children'][0]['children'][0]['attrs']['content']['innerContent']['desktop']['value'] = '<h2>SPKPROP Nuevo titulo</h2>';
	// attr change: section 2 background colour
	$t[1]['attrs']['module']['decoration']['background']['desktop']['value']['color'] = '#ff0000';
	// module added in section 1 column
	$t[0]['children'][0]['children'][0]['children'][] = array('name'=>'divi/button','attrs'=>array('button'=>array('innerContent'=>array('desktop'=>array('value'=>array('text'=>'SPKADDED Contactar','linkUrl'=>'https://example.com/c'))))),'children'=>array());
	return $t;
}
function spk_markup($tree) {
	return NexoForge\Content\TreeSerializer::serialize($tree, (new NexoForge\Divi\Gateway())->version());
}
