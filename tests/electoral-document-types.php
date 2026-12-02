<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
$checks=0;
function assertType(bool $ok,string $label):void{global $checks;ensure($ok,$label);$checks++;echo "OK $label\n";}
function typeDocument(string $text,int $confidence=99,string $kind='sufragar'):array{return ElectoralCertificate::parse(array_map(fn($t)=>['text'=>$t,'confidence'=>$confidence],explode("\n",$text)),$kind)+['sha256'=>hash('sha256',$text),'file'=>'muestra-ficticia.png'];}
function typeReport(array $docs,string $kind='sufragar'):array{return ['kind'=>$kind,'documents'=>$docs,'reasons'=>[]];}
foreach(['sufragar','jurado'] as $kind){
 foreach(['CERTIFICADO LABORAL','FACTURA ELECTRONICA','HISTORIA CLINICA','CERTIFICADO DE ESTUDIOS','INFORMACION PRESUPUESTAL Y BANCARIA PARA PAGOS SEB SELECCIONE UNA CUENTA'] as $text){
  $d=typeDocument($text,99,$kind);assertType($d['unrelated_type']!=='','Clasifica '.$text.' como documento ajeno');
  try{ElectoralCertificate::validate(typeReport([$d],$kind),'1234567890',[['date'=>'2026-12-03']]);throw new RuntimeException('Admitió otro documento');}catch(DomainException $e){assertType(str_contains($e->getMessage(),'otro tipo de soporte'),'Bloquea documento ajeno para '.$kind);}
 }
}
foreach([typeDocument('',99),typeDocument('CERTIFICADO LABORAL',50),typeDocument('REGISTRADURIA CERTIFICADO ELECTORAL'),typeDocument('CERTIFICADO ELECTORAL')] as $doc){
 assertType(ElectoralCertificate::validate(typeReport([$doc]),'1234567890',[['date'=>'2026-12-03']])['status']==='manual','Lectura dudosa o parcial conserva revisión manual');
}
$valid=typeDocument("REGISTRADURIA NACIONAL\nCERTIFICADO ELECTORAL\nCEDULA 1234567890\nELECCIONES 29 DE NOVIEMBRE DE 2026");
assertType(!typeDocument('SELECCIONE UNA CUENTA')['electoral_hint'],'Seleccionar no se confunde con elecciones');
assertType(ElectoralCertificate::validate(typeReport([$valid,typeDocument('CERTIFICADO LABORAL')]),'1234567890',[['date'=>'2026-12-03']],'2026-12-02')['status']==='verified','Certificado válido acompañado de otro soporte sigue permitido');
try{ElectoralCertificate::validate(typeReport([typeDocument('CERTIFICADO LABORAL'),typeDocument('')]),'1234567890',[['date'=>'2026-12-03']]);throw new RuntimeException('Una página vacía eludió el bloqueo');}catch(DomainException){assertType(true,'Página vacía no evita el bloqueo del soporte ajeno legible');}
assertType(ElectoralCertificate::validate(typeReport([]),'1234567890',[['date'=>'2026-12-03']])['status']==='manual','Fallo técnico sin lectura conserva revisión manual');
$generic='DOCUMENTO DE INFORMACION GENERAL PARA REALIZAR EL SEGUIMIENTO DE LAS ACTIVIDADES PROGRAMADAS DURANTE EL PERIODO DEL CONTRATO INCLUYE LAS TAREAS EJECUTADAS LOS RESULTADOS OBTENIDOS Y LAS OBSERVACIONES DEL RESPONSABLE';
foreach(['sufragar','jurado'] as $kind){
 foreach([$generic,$generic.' ELECCIONES',$generic.' SELECCIONE UNA OPCION'] as $text){
  $doc=typeDocument($text,99,$kind);assertType($doc['sufficient_text'],'Texto suficiente evaluado para '.$kind);
  try{ElectoralCertificate::validate(typeReport([$doc],$kind),'1234567890',[['date'=>'2026-12-03']]);throw new RuntimeException('Se permitió documento genérico');}catch(DomainException){assertType(true,'Bloquea texto ajeno sin depender de título conocido: '.$kind);}
 }
 $weak=typeDocument($generic,60,$kind);assertType(ElectoralCertificate::validate(typeReport([$weak],$kind),'1234567890',[['date'=>'2026-12-03']])['status']==='manual','Texto de baja confianza conserva revisión manual: '.$kind);
 $partial=typeDocument($kind==='jurado'?'CONSTANCIA DE SERVICIO COMO JURADO DE VOTACION':'CERTIFICADO ELECTORAL',99,$kind);
 assertType(ElectoralCertificate::validate(typeReport([$partial],$kind),'1234567890',[['date'=>'2026-12-03']])['status']==='manual','Indicios del tipo esperado con datos faltantes requieren revisión manual: '.$kind);
 assertType(ElectoralCertificate::validate(typeReport([typeDocument($generic,99,$kind),$partial],$kind),'1234567890',[['date'=>'2026-12-03']])['status']==='manual','Anexo ajeno no impide revisión de certificado parcial: '.$kind);
}
echo "$checks comprobaciones correctas.\n";
