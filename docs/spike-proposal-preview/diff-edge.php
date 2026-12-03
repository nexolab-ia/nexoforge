<?php
$argv = array('x','none'); 
$src = file_get_contents(__DIR__ . '/diff-run.php'); $src = substr($src, 0, strpos($src, '$which = '));
eval('?>'.$src);
$col = fn(array $kids)=>array('name'=>'divi/section','attrs'=>array(),'children'=>array(array('name'=>'divi/row','attrs'=>array(),'children'=>array(array('name'=>'divi/column','attrs'=>array(),'children'=>$kids)))));
$base = array($col(array(text_node('<p>Alpha alpha alpha</p>'), text_node('<p>Bravo bravo bravo</p>'))));
$new  = array($col(array(text_node('<p>Charlie delta echo</p>'), text_node('<p>Foxtrot golf hotel</p>'))));
run('R8. dos textos reescritos por completo (ninguna similitud)', $base, $new);
$base = array($col(array(text_node('<p>Igual</p>'), text_node('<p>Igual</p>'), button_node('Ir','/x'))));
$new  = array($col(array(text_node('<p>Igual</p>'), button_node('Ir','/x'))));
run('R9. dos módulos idénticos y se quita uno', $base, $new);
$base = array($col(array(text_node('<p>Primero con bastante texto para comparar</p>'), text_node('<p>Segundo con otro texto distinto del anterior</p>'))));
$new  = array($col(array(text_node('<p>Segundo con otro texto distinto del anterior, editado</p>'), text_node('<p>Primero con bastante texto para comparar</p>'))));
run('R10. dos textos intercambiados y uno editado', $base, $new);
