<?php
$edit=!empty($_GET['id'])?row('SELECT * FROM requests WHERE id=?',[(int)$_GET['id']]):null;
if($edit)ensureVisibleRequest($edit);
if ($edit) ensure((int)$edit['user_id']===(int)$u['id'] && $edit['status']==='returned','Solo puede editar solicitudes propias devueltas.');
$form=$_SERVER['REQUEST_METHOD']==='POST'?$_POST:($edit??[]);
if($edit && $_SERVER['REQUEST_METHOD']!=='POST') {
    $snapshot=json_decode($edit['snapshot'],true);
    $form['jury_role']=$snapshot['jury_role']??'';
    $form['medical_appointment']=isset($snapshot['medical_appointment'])?($snapshot['medical_appointment']===true?'1':'0'):'';
}
$slots=$form['slots']??($edit?array_map(fn($s)=>['date'=>$s['date'],'start'=>$s['start_time'],'end'=>$s['end_time'],'mode'=>(int)$s['is_full_day']===1?'full':'hours'],rows('SELECT * FROM request_slots WHERE request_id=? ORDER BY date,start_time',[$edit['id']])):[['date'=>'','start'=>isOfficialWorker($u)?'07:00':'07:30','end'=>isOfficialWorker($u)?'09:00':'09:30','mode'=>'hours']]);
$cats=rows("SELECT * FROM categories WHERE slug!='bici' AND ".visibleCategorySql('')." ORDER BY id");
$selectedCategory=null;
foreach($cats as $candidate) if((int)$candidate['id']===(int)($form['category_id']??0)) $selectedCategory=$candidate;
if(($selectedCategory['slug']??'')==='acto')foreach($slots as &$slotForAct)$slotForAct['mode']='hours';unset($slotForAct);
$ordinary=($selectedCategory['slug']??'')==='ordinario';
$medicalAnswer=$form['medical_appointment']??'';
$supportRequired=$selectedCategory!==null && ((int)$selectedCategory['supports_required']===1 || ($ordinary && $medicalAnswer==='1'));
$existingSupports=$edit?(int)row('SELECT COUNT(*) n FROM attachments WHERE request_id=?',[$edit['id']])['n']:0;
$annualAvailability=[];
$year=(int)date('Y');
$birthdayYears=date('m-d')<='01-30'?[$year,$year-1]:[$year];
$birthdayWindows=[];
if(validDate($u['birth_date']??''))foreach($birthdayYears as $benefitYear)$birthdayWindows[$benefitYear]=AnnualLeave::birthdayWindow($u['birth_date'],$benefitYear);
foreach ($cats as $candidate) {
    $slug=$candidate['slug'];
    if (!in_array($slug,AnnualLeave::TYPES,true)) continue;
    foreach ($slug==='cumpleanos'?[$year,$year-1]:[$year] as $benefitYear) {
        $annualAvailability[$slug][$benefitYear]=AnnualLeave::remaining($wf,(int)$u['id'],$candidate,$benefitYear,$edit?(int)$edit['id']:null);
    }
}
$recessPeriod=WorkCalendar::schoolBreak($year);
$recessDates=(new WorkCalendar(isOfficialWorker($u)))->schoolBreakDates(new DateTimeImmutable());
$isRecess=($selectedCategory['slug']??'')==='receso';
if(isset(WorkCalendar::CONSECUTIVE_LEAVE_DAYS[$selectedCategory['slug']??''])) $slots=[array_replace($slots[0]??['date'=>''],['mode'=>'full'])];
?>
<p class="page-intro"><?=$edit?'Corrige los datos y reenvía la solicitud. Se iniciará una nueva ronda de aprobación.':'Completa los datos de tu solicitud. Los campos con * son obligatorios.'?></p>
<form method="post" enctype="multipart/form-data" class="request-form" id="request-form" data-birthday-windows="<?=e(json_encode($birthdayWindows,JSON_THROW_ON_ERROR))?>" data-minimum-date="<?=date('Y-m-d',strtotime('-2 years'))?>" data-year="<?=$year?>" data-annual-availability="<?=e(json_encode($annualAvailability,JSON_THROW_ON_ERROR))?>"><?=csrf()?><input type="hidden" name="action" value="submit"><?php if($edit): ?><input type="hidden" name="id" value="<?=(int)$edit['id']?>"><?php endif; ?>
<div class="request-main"><section class="panel form-panel"><h2><span class="section-number">01</span> Datos del funcionario</h2><div class="identity-grid"><div><span>Nombre completo</span><strong><?=e($u['name'])?></strong></div><div><span>Cédula</span><strong><?=e($u['identification'])?></strong></div><div><span>Cargo</span><strong><?=e($u['job_title'])?></strong></div><?php if(!empty($u['job_category'])): ?><div><span>Categoría</span><strong><?=e($u['job_category'])?></strong></div><?php endif; ?><div><span>Dependencia</span><strong><?=e($u['department'])?></strong></div></div><p class="fine">Si alguno de tus datos es incorrecto, solicita su actualización a Talento Humano.</p></section>
<section class="panel form-panel"><h2><span class="section-number">02</span> Tipo y motivo</h2><label>Tipo de solicitud *<select name="category_id" id="category" required><option value="">Selecciona un tipo</option><?php $last=''; foreach($cats as $c): if($last!==$c['family']) { if($last!=='') echo '</optgroup>'; echo '<optgroup label="'.e(familyLabel($c['family'])).'">'; $last=$c['family']; } ?><option value="<?=(int)$c['id']?>" data-slug="<?=e($c['slug'])?>" data-family="<?=e($c['family'])?>" data-supports="<?=e($c['supports'])?>" data-supports-required="<?=(int)$c['supports_required']?>" <?=(int)($form['category_id']??0)===(int)$c['id']?'selected':''?>><?=e($c['name'])?></option><?php endforeach; if($last!=='') echo '</optgroup>'; ?></select></label><label <?=!$ordinary?'hidden':''?>>¿El permiso es para una cita médica? *<select name="medical_appointment" id="medical-appointment" <?=$ordinary?'required':'disabled'?>><option value="">Selecciona una opción</option><option value="1" <?=$medicalAnswer==='1'?'selected':''?>>Sí</option><option value="0" <?=$medicalAnswer==='0'?'selected':''?>>No</option></select><small>Para una cita médica debes adjuntar un soporte. El tiempo solicitado queda exento del cupo semestral.</small></label><label>Justificación *<textarea name="justification" rows="4" minlength="10" maxlength="5000" required placeholder="Describe el motivo de tu solicitud."><?=e($form['justification']??'')?></textarea></label><label id="jury-role-field" hidden>Solicita el compensatorio como<select name="jury_role" id="jury-role"><option value="">Seleccione</option><option value="clavero" <?=($form['jury_role']??'')==='clavero'?'selected':''?>>Clavero</option><option value="jurado" <?=($form['jury_role']??'')==='jurado'?'selected':''?>>Jurado de votación</option></select><small>Una única jornada completa. Para jurado se verifica por OCR la constancia de prestación del servicio y el plazo de 45 días hábiles siguientes a las elecciones.</small></label><label id="birthday-year-field" hidden>Vigencia del beneficio de Cumpleaños<select name="birthday_year"><?php foreach($birthdayYears as $birthdayYear): ?><option value="<?=$birthdayYear?>" <?=(int)($form['birthday_year']??date('Y'))===$birthdayYear?'selected':''?>><?=$birthdayYear?></option><?php endforeach; ?></select><small>Puedes registrar anticipadamente, pero el disfrute debe ser el mismo día de cumpleaños o posterior en la vigencia elegida. Se solicita por jornadas completas. Los nacidos en diciembre pueden elegir la vigencia anterior para disfrutarla hasta el 30 de enero siguiente. La fecha de nacimiento la registra Talento Humano.</small></label><label id="relationship-field" hidden>Parentesco *<input name="relationship" value="<?=e($form['relationship']??'')?>" maxlength="150"></label></section>
<section class="panel form-panel"><div class="panel-header flush"><h2><span class="section-number">03</span> Fechas y horarios</h2><button type="button" class="button secondary small" id="add-slot"><?=icon('plus')?> Agregar fecha</button></div><p class="muted"><?=isOfficialWorker($u)?'Trabajador oficial: lunes a viernes de 07:00 a 15:00, jornada continua de 8 horas y cupo ordinario semestral de 24 horas. Se aplican los horarios temporales de esta vinculación.':'La duración solicitada excluye almuerzos, fines de semana y festivos, y se calcula según la jornada laboral configurada.'?></p><section class="alert warning" id="school-break-guide" <?=$isRecess?'':'hidden'?> aria-label="Semana de receso escolar">
<?php if(!$recessPeriod): ?>
    Talento Humano aún no ha registrado la semana de receso escolar de <?=$year?>.
<?php else: ?>
    <strong>Receso escolar del <?=e(date('d/m/Y',strtotime($recessPeriod['start'])))?> al <?=e(date('d/m/Y',strtotime($recessPeriod['end'])))?></strong>
    <?php if(!$recessDates): ?>
        <p>El intervalo registrado no contiene jornadas laborables.</p>
    <?php else: ?>
        <ul class="plain-list">
        <?php foreach($recessDates as $date=>$available): ?>
            <li><?=e(date('d/m/Y',strtotime($date)))?> · <?=$available?'Disponible para seleccionar':'Jornada finalizada'?></li>
        <?php endforeach; ?>
        </ul>
        <?php if(!in_array(true,$recessDates,true)): ?><p>Todas las jornadas del receso finalizaron. El formulario solo admite jornadas vigentes o futuras.</p><?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</section><p class="muted" id="annual-days-guide" role="status" hidden></p><div id="slots"><?php require ROOT.'/views/slot-fields.php'; ?></div><div id="bereavement-guide" data-leave-days="<?=e(json_encode(WorkCalendar::CONSECUTIVE_LEAVE_DAYS))?>" hidden><h3>Segundo al sexto día de disfrute</h3><p>La fecha que eliges es el primer día. El sistema calcula los días 2 al 6 según el calendario laboral y los actualiza si cambias la primera fecha.</p><ol start="2" aria-label="Días 2 al 6 de disfrute calculados automáticamente" aria-live="polite"></ol></div><label>Justificación de urgencia o excepción de anticipación<textarea name="exception_reason" rows="2" maxlength="3000" placeholder="Justifica si no se cumplen las 48 horas calendario en días hábiles."><?=e($form['exception_reason']??'')?></textarea><small>El plazo cuenta todas las horas de lunes a viernes y excluye sábados, domingos y festivos. Si no se cumplen las 48 horas, justifica la excepción para revisión del aprobador. Puedes registrar un periodo que ya comenzó si aún no ha terminado, explicando la urgencia. No se admiten periodos completamente terminados.</small></label></section>
<section class="panel form-panel" id="allocation-panel" data-daily-limit="<?=intdiv(ordinaryQuotaLimit($u),3)?>" hidden>
<h2>Horas por acto administrativo</h2>
<p class="muted">La suma de las horas elegidas debe coincidir con el tiempo solicitado. Máximo diario <?=e(hours(intdiv(ordinaryQuotaLimit($u),3)))?>, incluso con horario temporal.</p>
<p id="allocation-summary" role="status" aria-live="polite"></p>
<?php
$allocationValues=[];
foreach(($form['allocations']??($edit?rows('SELECT act_id id,minutes/60 hours FROM allocations WHERE request_id=?',[$edit['id']]):[])) as $value) {
    $allocationValues[(int)$value['id']]=$value['hours'];
}
$today=date('Y-m-d');
$availableActs=[];
$unavailableActs=[];
foreach(rows("SELECT * FROM acts WHERE user_id=? AND status='approved' ORDER BY expires_on,id",[$u['id']]) as $act) {
    $ownReserved=$edit?(int)row("SELECT COALESCE(SUM(minutes-returned_minutes),0) n FROM allocations WHERE request_id=? AND act_id=? AND state='reserved'",[$edit['id'],$act['id']])['n']:0;
    $balance=max(0,$wf->available($act)+$ownReserved);
    if ($balance>0 && $act['expires_on']>=$today) $availableActs[]=$act+['available_minutes'=>$balance];
    else $unavailableActs[]=$act;
}
?>
<h3>Con horas disponibles para disfrutar</h3>
<?php if(!$availableActs): ?><p>No tienes actos vigentes con saldo disponible. <a href="/?page=acts">Consultar actos administrativos</a></p><?php endif; ?>
<?php foreach($availableActs as $i=>$act): ?>
<div class="allocation-row">
    <div><strong><?=e($act['number'])?></strong><small><?=e(actOriginLabel($act['origin']??null))?> · Vence <?=e($act['expires_on'])?> · Disponible <?=e(hours($act['available_minutes']))?></small></div>
    <input type="hidden" name="allocations[<?=$i?>][id]" value="<?=(int)$act['id']?>">
    <label>Horas a usar<input type="number" name="allocations[<?=$i?>][hours]" data-allocation-hours data-origin="<?=e(actOriginKey($act['origin']??null))?>" min="0" max="<?=e($act['available_minutes']/60)?>" step="0.05" value="<?=e($allocationValues[(int)$act['id']]??'0')?>"></label>
</div>
<?php endforeach; ?>
<h3>Sin horas disponibles para asignar</h3>
<?php if(!$unavailableActs): ?><p>No hay actos en este grupo.</p><?php endif; ?>
<ul class="plain-list">
<?php foreach($unavailableActs as $act): ?>
<li><strong><?=e($act['number'])?> · <?=e(actOriginLabel($act['origin']??null))?></strong><span><?=$act['expires_on']<$today?'Vencido el '.e($act['expires_on']):'Horas totalmente asignadas o reservadas'?></span></li>
<?php endforeach; ?>
</ul>
</section>
<section class="panel form-panel"><h2><span class="section-number">04</span> Documentos de soporte</h2><p class="alert warning" id="electoral-guide" hidden>Para Sufragar, el sistema leerá el certificado electoral colombiano y contrastará cédula y fecha de elecciones. El disfrute debe estar entre el día siguiente y el día 30 calendario. Una inconsistencia detectada impide el envío; si no puede leer el soporte, se registrará con revisión manual obligatoria.</p><p id="supports-guide" class="muted">Selecciona un tipo para consultar los soportes.</p><label class="upload-zone"><?=icon('download')?><strong id="supports-label"><?=$selectedCategory?($supportRequired?'Selecciona tus archivos *':'Selecciona tus archivos (opcional)'):'Selecciona tus archivos'?></strong><span>PDF, JPG o PNG · Hasta 2 MB por archivo · Máximo 5 por solicitud</span><input name="supports[]" type="file" accept=".pdf,.jpg,.jpeg,.png" multiple data-existing-supports="<?=$existingSupports?>" <?=$supportRequired && !$existingSupports?'required':''?>></label><p class="fine" id="supports-retention-note" hidden>Si hay un error de validación, los archivos seguirán seleccionados mientras mantengas este formulario abierto. Corrige los datos y vuelve a enviar.</p><?php if($edit): ?><p class="fine">Los soportes existentes se conservarán junto con los nuevos.</p><?php endif; ?></section>
<div class="form-actions"><a class="button secondary" href="/?page=requests">Volver</a><button class="button" type="submit">Enviar a aprobación <?=icon('arrow')?></button></div></div>
<aside class="request-summary panel"><span class="eyebrow">RESUMEN DEL TRÁMITE</span><h2>Tu solicitud</h2><div class="summary-total" id="total-minutes" aria-live="polite">0 h 00 min</div><span class="muted">Tiempo laborable solicitado</span><div id="act-origin-summary" hidden><p><strong>Origen del compensatorio</strong></p><p data-act-origin-label aria-live="polite"></p></div><div id="ordinary-quota-summary" hidden><hr><p><strong>Descuento estimado del cupo semestral</strong></p><p id="ordinary-quota-value" aria-live="polite"></p></div><hr><p><strong>Ruta de aprobación</strong></p><p id="route-guide" data-high-rank="<?=e($u['high_rank'])?>">Selecciona el tipo y las fechas.</p><hr><p><strong>Antes de enviar</strong></p><p class="fine">Revisa las fechas y los soportes. Las novedades se enviarán a <?=e($u['email'])?>.</p><p class="fine">Las citas médicas con soporte están exentas del cupo semestral de Ordinario-Remunerado.</p></aside></form>
