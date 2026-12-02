<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
$checks=0;
function assertType(bool $ok,string $label):void{global $checks;ensure($ok,$label);$checks++;echo "OK $label\n";}
function typeDocument(string $text,int $confidence=99,string $kind='sufragar'):array{return ElectoralCertificate::parse(array_map(fn($t)=>['text'=>$t,'confidence'=>$confidence],explode("\n",$text)),$kind)+['sha256'=>hash('sha256',$text),'file'=>'muestra-ficticia.png'];}
function typeReport(array $docs,string $kind='sufragar'):array{return ['kind'=>$kind,'documents'=>$docs,'reasons'=>[]];}
foreach(['sufragar','jurado'] as $kind){
 foreach(['CERTIFICADO LABORAL','FACTURA ELECTRONICA','HISTORIA CLINICA','CERTIFICADO DE ESTUDIOS'] as $text){
  $d=typeDocument($text,99,$kind);assertType($d['unrelated_type']!=='','Clasifica '.$text.' como documento ajeno');
  try{ElectoralCertificate::validate(typeReport([$d],$kind),'1234567890',[['date'=>'2026-12-03']]);throw new RuntimeException('Admitió otro documento');}catch(DomainException $e){assertType(str_contains($e->getMessage(),'otro tipo de soporte'),'Bloquea documento ajeno para '.$kind);}
 }
}
foreach([typeDocument('',99),typeDocument('CERTIFICADO LABORAL',50),typeDocument('REGISTRADURIA CERTIFICADO ELECTORAL'),typeDocument('CERTIFICADO LABORAL REGISTRADURIA ELECCIONES')] as $doc){
 assertType(ElectoralCertificate::validate(typeReport([$doc]),'1234567890',[['date'=>'2026-12-03']])['status']==='manual','Lectura dudosa o parcial conserva revisión manual');
}
$valid=typeDocument("REGISTRADURIA NACIONAL\nCERTIFICADO ELECTORAL\nCEDULA 1234567890\nELECCIONES 29 DE NOVIEMBRE DE 2026");
assertType(ElectoralCertificate::validate(typeReport([$valid,typeDocument('CERTIFICADO LABORAL')]),'1234567890',[['date'=>'2026-12-03']],'2026-12-02')['status']==='verified','Certificado válido acompañado de otro soporte sigue permitido');
assertType(ElectoralCertificate::validate(typeReport([typeDocument('CERTIFICADO LABORAL'),typeDocument('')]),'1234567890',[['date'=>'2026-12-03']])['status']==='manual','Página inconclusa conserva revisión manual');
assertType(ElectoralCertificate::validate(typeReport([]),'1234567890',[['date'=>'2026-12-03']])['status']==='manual','Fallo técnico sin lectura conserva revisión manual');
echo "$checks comprobaciones correctas.\n";
