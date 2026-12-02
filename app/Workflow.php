<?php
declare(strict_types=1);

final class Workflow {
    public WorkCalendar $calendar;
    public function __construct() { $this->calendar=new WorkCalendar(); }
    public function approver(string $role,array $owner,?string $date=null): int {
        $designation=in_array($role,['manager','subsecretary'],true)?designation($role,$role==='manager'?(int)$owner['department_id']:null,$date):null;
        $id=$designation?(int)$designation['user_id']:($role==='manager'?(int)$owner['manager_id']:(int)setting($role.'_id'));
        if ($id===(int)$owner['id']) $id=$designation?(int)$designation['alternate_id']:($role==='manager'?(int)$owner['deputy_manager_id']:(int)setting($role.'_alternate_id'));
        $u=row('SELECT * FROM user_profiles WHERE id=? AND active=1',[$id]);
        ensure($u!==null && hasRole($u,$role) && $id!==(int)$owner['id'],'Falta un aprobador activo o suplente válido para el rol '.['manager'=>'jefe inmediato','subsecretary'=>'subsecretario','mayor'=>'alcalde'][$role].'. Talento Humano debe configurar la asignación.');
        return $id;
    }
    public function route(array $owner,array $category,int $minutes,?string $date=null): array {
        $roles=$owner['high_rank']!=='' && $category['family']==='permiso' ? ['mayor'] : ($category['slug']==='ordinario' && $minutes<=120?['manager']:['manager','subsecretary']);
        $route=[]; foreach ($roles as $role) {
            $designation=in_array($role,['manager','subsecretary'],true)?designation($role,$role==='manager'?(int)$owner['department_id']:null,$date):null;
            $route[]=['role'=>$role,'assigned_user_id'=>$this->approver($role,$owner,$date),'designation_id'=>$designation['id']??null];
        }
        return $route;
    }
    public function available(array $act): int {
        $used=(int)(row("SELECT COALESCE(SUM(minutes-returned_minutes),0) n FROM allocations WHERE act_id=? AND state IN ('reserved','consumed')",[$act['id']])['n']);
        return (int)$act['granted_minutes']-$used;
    }
    public function consumedSlot(array $slot,?string $until): int {
        if (!$until) return (int)$slot['minutes'];
        $sum=0;
        foreach (json_decode($slot['segments'],true,512,JSON_THROW_ON_ERROR) as [$a,$b]) $sum+=max(0,(int)((min(strtotime($until),strtotime(strlen($b)>5?$b:$slot['date'].' '.$b))-strtotime(strlen($a)>5?$a:$slot['date'].' '.$a))/60));
        return min((int)$slot['minutes'],$sum);
    }
    public function quota(int $user,string $semester,?int $exclude=null,array $proposedSlots=[],int $proposedDailyLimit=510): int {
        $days=[];
        $add=function(array $slot,int $limit,?string $until=null) use (&$days) {
            foreach ($this->slotDays($slot,$until) as $date=>$minutes) {
                $days[$date]['minutes']=($days[$date]['minutes']??0)+$minutes;
                $days[$date]['limit']=max($days[$date]['limit']??0,$limit);
            }
        };
        foreach (rows("SELECT s.*,r.status,r.cancelled_at,r.snapshot FROM request_slots s JOIN requests r ON r.id=s.request_id JOIN categories c ON c.id=r.category_id WHERE r.user_id=? AND c.slug='ordinario' AND r.status!='rejected' AND r.id!=? AND NOT (JSON_EXTRACT(r.snapshot,'$.medical_appointment') <=> CAST('true' AS JSON))",[$user,$exclude??0]) as $slot) {
            $snapshot=json_decode($slot['snapshot']??'{}',true)??[];
            $limit=intdiv((int)($snapshot['ordinary_quota_minutes']??ordinaryQuotaLimit($snapshot)),3);
            $add($slot,$limit,$slot['status']==='cancelled'?$slot['cancelled_at']:null);
        }
        foreach ($proposedSlots as $slot) $add($slot,$proposedDailyLimit);
        $sum=0;
        foreach ($days as $date=>$day) {
            $key=substr($date,0,4).'-'.((int)substr($date,5,2)<=6?'1':'2');
            if ($key===$semester) $sum+=min($day['minutes'],$day['limit']);
        }
        return $sum;
    }
    public function slotSemesters(array $slot,?string $until=null): array {
        $result=[];
        foreach ($this->slotDays($slot,$until) as $date=>$minutes) {
            $semester=substr($date,0,4).'-'.((int)substr($date,5,2)<=6?'1':'2');
            $result[$semester]=($result[$semester]??0)+$minutes;
        }
        return $result;
    }
    private function slotDays(array $slot,?string $until): array {
        $result=[];
        foreach (json_decode($slot['segments'],true,512,JSON_THROW_ON_ERROR) as [$a,$b]) {
            $from=new DateTimeImmutable(strlen($a)>5?$a:$slot['date'].' '.$a);$to=new DateTimeImmutable(strlen($b)>5?$b:$slot['date'].' '.$b);
            if ($until) $to=min($to,new DateTimeImmutable($until));
            for ($at=$from;$at<$to;$at=$next) {
                $next=min($to,$at->modify('tomorrow')->setTime(0,0));
                $date=$at->format('Y-m-d');
                $result[$date]=($result[$date]??0)+intdiv($next->getTimestamp()-$at->getTimestamp(),60);
            }
        }
        return $result;
    }
    public function submit(array $owner,array $input,array $files=[],?int $id=null,?DateTimeImmutable $clock=null): int {
        requirePermission($owner,'request.submit');
        $this->calendar=new WorkCalendar(isOfficialWorker($owner));
        $clock??=new DateTimeImmutable();
        $electoral=ElectoralCertificate::prepare($owner,$input,$files,$id);
        return atomic(function() use($owner,$input,$files,$id,$clock,$electoral) {
            $old=$id?row('SELECT * FROM requests WHERE id=?',[$id]):null;
            if ($id) ensure($old && (int)$old['user_id']===(int)$owner['id'] && $old['status']==='returned','Solo puede corregir una solicitud propia devuelta.');
            $category=row('SELECT * FROM categories WHERE id=?',[(int)($input['category_id']??0)]);
            ensure($category!==null,'Seleccione un tipo de solicitud.');
            ensure(!in_array($category['slug'],HIDDEN_LICENSE_SLUGS,true),'Este tipo de solicitud no está disponible.');
            ensure($category['slug']!=='bici','Bici usuario se tramita mediante Disfrute por acto administrativo. Seleccione ese tipo y un acto aprobado por Nómina.');
            $ordinary=$category['slug']==='ordinario';
            $medicalAnswer=$input['medical_appointment']??'';
            if ($ordinary) ensure(in_array($medicalAnswer,['0','1'],true),'Indique si el permiso Ordinario-Remunerado es para una cita médica.');
            $medical=$ordinary && $medicalAnswer==='1';
            $bereavement=$category['slug']==='luto';
            $fixedLeave=isset(WorkCalendar::CONSECUTIVE_LEAVE_DAYS[$category['slug']]);
            $slots=$fixedLeave
                ?$this->calendar->consecutiveLeaveSlots($category['slug'],(string)($input['slots'][0]['date']??''),$clock)
                :$this->calendar->slots($input['slots']??[],$clock);
            $total=array_sum(array_column($slots,'minutes'));
            if($category['slug']==='acto')$this->validateActWorkday($slots,$owner);
            $reason=trim($input['justification']??''); $exception=trim($input['exception_reason']??'');
            ensure(mb_strlen($reason)>=10 && mb_strlen($reason)<=5000,'La justificación debe contener entre 10 y 5.000 caracteres.');
            ensure(mb_strlen($exception)<=3000,'La justificación de excepción es demasiado extensa.');
            $first=$slots[0];
            $urgent=new DateTimeImmutable($first['start_at'])<=$clock;
            if ($urgent) ensure(mb_strlen($exception)>=10,'El disfrute ya comenzó. Justifique la urgencia del registro con al menos 10 caracteres.');
            if ($this->calendar->noticeMinutes($clock,new DateTimeImmutable($first['start_at']))<2880) ensure(mb_strlen($exception)>=10,'No se completan 48 horas calendario dentro de días hábiles. Debe justificar la excepción.');
            if (!$fixedLeave && $category['slug']!=='cumpleanos' && $category['max_minutes']!==null && (int)$category['policy_confirmed']===1) ensure($total<=(int)$category['max_minutes'],'La duración supera el límite configurado para este tipo.');
            $relationship=trim($input['relationship']??'');
            if ($category['slug']==='luto') ensure($relationship!=='','Indique el parentesco para la licencia por luto.');
            $existingFiles=$id?(int)row('SELECT COUNT(*) n FROM attachments WHERE request_id=?',[$id])['n']:0;
            if ($medical) ensure(count($files)+$existingFiles>=1,'Adjunte al menos un soporte de la cita médica.');
            if ((int)$category['supports_required']===1) ensure(count($files)+$existingFiles>=1,'Adjunte al menos un soporte.');
            ensure(!$files || count($files)+$existingFiles<=REQUEST_UPLOAD_MAX_FILES,'Una solicitud admite hasta cinco soportes en total.');
            foreach ($files as $file) ensure($file['size']<=REQUEST_UPLOAD_MAX_BYTES,'Cada soporte nuevo debe pesar máximo 2 MB.');
            $semesters=[];
            foreach ($slots as $s) {
                foreach ($this->slotSemesters($s) as $semester=>$minutes) $semesters[$semester]=($semesters[$semester]??0)+$minutes;
                if ($bereavement) {
                    $conflict=row("SELECT r.id FROM request_slots s JOIN requests r ON r.id=s.request_id
                        WHERE r.user_id=? AND r.id!=? AND r.status NOT IN ('rejected','cancelled') AND s.date=? LIMIT 1",
                        [$owner['id'],$id??0,$s['date']]);
                    ensure(!$conflict,'La jornada de luto del '.date('d/m/Y',strtotime($s['date'])).' ya está registrada en otra solicitud activa.');
                }
                $overlap=row("SELECT r.id FROM request_slots s JOIN requests r ON r.id=s.request_id WHERE r.user_id=? AND r.id!=? AND r.status NOT IN ('rejected','cancelled') AND COALESCE(s.start_at,CONCAT(s.date,' ',s.start_time,':00'))<? AND COALESCE(s.end_at,CONCAT(s.date,' ',s.end_time,':00'))>? LIMIT 1",[$owner['id'],$id??0,$s['end_at'],$s['start_at']]);
                ensure(!$overlap,'El horario se cruza con otra solicitud activa.');
            }
            if ($ordinary) foreach ($semesters as $semester=>$minutes) {
                ensure(substr($semester,0,4)===$clock->format('Y'),'El Ordinario-Remunerado debe disfrutarse en el año en curso.');
                if (!$medical) {
                    $limit=ordinaryQuotaLimit($owner);
                    ensure($this->quota((int)$owner['id'],$semester,$id,$slots,intdiv($limit,3))<=$limit,'La solicitud excede el cupo de '.hours($limit).' del semestre '.$semester.'.');
                }
            }
            $birthdayYear=null;
            $year=(int)$clock->format('Y');
            if ($category['slug']==='cumpleanos') {
                $birth=$owner['birth_date']??'';
                ensure(validDate($birth) && $birth<$clock->format('Y-m-d'),'Talento Humano debe registrar una fecha de nacimiento válida antes de solicitar Cumpleaños.');
                $birthdayYear=filter_var($input['birthday_year']??$year,FILTER_VALIDATE_INT);
                ensure($birthdayYear!==false && $birthdayYear>=$year-1 && $birthdayYear<=$year,'Seleccione una vigencia de cumpleaños válida.');
                AnnualLeave::validateBirthdayDates($birth,$birthdayYear,$slots);
            }
            if (in_array($category['slug'],AnnualLeave::TYPES,true)) {
                $benefitYear=$birthdayYear??$year;
                $recess=$category['slug']==='receso'?$this->calendar->schoolBreakDays($clock):[];
                foreach ($slots as $slot) {
                    ensure((int)$slot['is_full_day']===1,'Para '.$category['name'].' seleccione Día completo.');
                    $date=$slot['date'];
                    $carry=$birthdayYear!==null && substr($birth,5,2)==='12' && $date>=($benefitYear+1).'-01-01' && $date<=($benefitYear+1).'-01-30';
                    ensure((int)substr($date,0,4)===$benefitYear || $carry,$birthdayYear===null
                        ?'Las fechas deben pertenecer a la vigencia '.$year.'.'
                        :'Las fechas de Cumpleaños deben estar en la vigencia elegida. Los nacidos en diciembre pueden disfrutarlas hasta el 30 de enero siguiente.');
                    if ($category['slug']==='receso') ensure(in_array($date,$recess,true),'Seleccione un día hábil disponible de la semana de receso escolar registrada para '.$year.'.');
                }
                $remaining=AnnualLeave::remaining($this,(int)$owner['id'],$category,$benefitYear,$id);
                if ($remaining!==null) ensure(count($slots)<=$remaining,'Para '.$category['name'].' quedan '.$remaining.' día(s) completo(s) disponibles en la vigencia '.$benefitYear.'.');
            }
            $route=$this->route($owner,$category,$total,$clock->format('Y-m-d'));
            $revision=$old?(int)$old['revision']+1:1;
            if($category['slug']==='jurado') {
                ensure(in_array($input['jury_role']??'', ['jurado','clavero'],true),'Seleccione si solicita por clavero o por jurado.');
                ensure(count($slots)===1 && (int)$slots[0]['is_full_day']===1,'Clavero o jurado permite una única jornada completa de disfrute. Seleccione Día completo.');
            }
            $snapshotData=array_intersect_key($owner,array_flip(['name','identification','job_title','code','grade','department','appointment_type','job_category','high_rank']));
            $snapshotData['ordinary_quota_minutes']=ordinaryQuotaLimit($owner);
            if($birthdayYear!==null)$snapshotData['birth_date']=$birth;
            if ($ordinary) $snapshotData['medical_appointment']=$medical;
            if($category['slug']==='acto'){ $snapshotData['act_workdays']=[];foreach($slots as $slot)$snapshotData['act_workdays'][$slot['date']]=$this->calendar->periods($slot['date']); }
            if($category['slug']==='jurado') $snapshotData['jury_role']=$input['jury_role'];
            if($electoral!==null) $snapshotData['electoral_check']=ElectoralCertificate::validate($electoral,$owner['identification'],$slots,$clock->format('Y-m-d'));
            if ($old) {
                $previousSnapshot=json_decode($old['snapshot'],true,512,JSON_THROW_ON_ERROR);
                if (isset($previousSnapshot['archived_data'])) $snapshotData['archived_data']=$previousSnapshot['archived_data'];
            }
            $snapshot=json_encode($snapshotData,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $data=['user_id'=>$owner['id'],'category_id'=>$category['id'],'status'=>'pending','justification'=>$reason,'exception_reason'=>$exception,'relationship'=>$relationship,'total_minutes'=>$total,'snapshot'=>$snapshot,'revision'=>$revision,'updated_at'=>now(),'route_note'=>implode(' → ',array_column($route,'role')),'department_id'=>$owner['department_id'],'birthday_year'=>$birthdayYear];
            if (!$old) $id=insert('requests',$data+['created_at'=>now()]);
            else {
                run('UPDATE requests SET category_id=?,status=?,justification=?,exception_reason=?,relationship=?,total_minutes=?,snapshot=?,revision=?,updated_at=?,route_note=? WHERE id=?',[$data['category_id'],'pending',$reason,$exception,$relationship,$total,$snapshot,$revision,now(),$data['route_note'],$id]);
                run('UPDATE requests SET department_id=?,birthday_year=? WHERE id=?',[$owner['department_id'],$birthdayYear,$id]);
                run('DELETE FROM request_slots WHERE request_id=?',[$id]);
                run("UPDATE approvals SET status='skipped' WHERE request_id=? AND status='waiting'",[$id]);
                run('DELETE FROM allocations WHERE request_id=?',[$id]);
            }
            foreach ($slots as $s) insert('request_slots',$s+['request_id'=>$id]);
            if ($category['slug']==='acto') {
                $allocated=0; $seen=[];
                ensure(is_array($input['allocations']??[]),'La selección de actos no es válida.');
                foreach ($input['allocations']??[] as $a) {
                    ensure(is_array($a),'La selección de actos no es válida.');
                    $hours=trim((string)($a['hours']??''));if($hours===''||(is_numeric($hours)&&(float)$hours===0.0))continue;
                    ensure(!empty($a['id']),'Seleccione el acto para las horas indicadas.');
                    $amount=self::hourInput((string)$a['hours']);
                    $act=row("SELECT * FROM acts WHERE id=? AND user_id=? AND status='approved'",[(int)$a['id'],$owner['id']]);
                    ensure($act!==null,'Seleccione un acto aprobado de su propiedad.');
                    ensure(!in_array($act['id'],$seen,true),'No repita un acto en la misma solicitud.'); $seen[]=$act['id'];
                    $lastEnjoyed=max(array_map(fn($s)=>date('Y-m-d',strtotime($s['end_at'])-1),$slots));
                    ensure($act['issued_on']<=substr($first['start_at'],0,10) && $act['expires_on']>=$lastEnjoyed && $act['expires_on']>=$clock->format('Y-m-d'),'El acto no está vigente para todas las fechas solicitadas.');
                    ensure($this->available($act)>=$amount,'El acto '.$act['number'].' no tiene saldo suficiente.');
                    insert('allocations',['request_id'=>$id,'act_id'=>$act['id'],'minutes'=>$amount]); $allocated+=$amount;
                }
                ensure($allocated===$total,'La suma de horas asignadas a los actos debe coincidir con el tiempo solicitado: '.hours($total).'.');
            }
            foreach ($route as $i=>$step) insert('approvals',$step+['request_id'=>$id,'revision'=>$revision,'step'=>$i+1]);
            saveUploads($files,(int)$owner['id'],$id);
            event((int)$owner['id'],$old?'Solicitud corregida':'Solicitud registrada','Revisión '.$revision.' · '.hours($total),$id);
            if(isset($snapshotData['electoral_check'])) event((int)$owner['id'],'Validación de certificado electoral',ElectoralCertificate::summary($snapshotData['electoral_check']),$id);
            if ($urgent) event((int)$owner['id'],'Registro urgente durante el disfrute',$exception,$id);
            notify((int)$route[0]['assigned_user_id'],'Solicitud pendiente TH-'.$id,'Tiene una solicitud pendiente de revisión. Ingrese a la aplicación para consultar los soportes.'.(isset($snapshotData['electoral_check']) && $snapshotData['electoral_check']['status']==='manual'?' ATENCIÓN: revisión manual obligatoria del certificado electoral.':''));
            notifyTemplate((int)$owner['id'],'request_registered',['{radicado}'=>'TH-'.str_pad((string)$id,6,'0',STR_PAD_LEFT)]);
            captureBalances((int)$owner['id']);
            return $id;
        });
    }
    public static function hourInput(string $hours): int {
        ensure(is_numeric($hours) && (float)$hours>0 && (float)$hours<=100000,'Ingrese un total de horas positivo y válido.');
        $raw=(float)$hours*60; ensure(round($raw)>0 && abs($raw-round($raw))<0.001,'Las horas deben equivaler a minutos enteros positivos.');
        return (int)round($raw);
    }
    public function validateActWorkday(array $slots,array $person,?array $schedules=null):void {
        ensure($slots!==[],'Seleccione al menos una fecha para el compensatorio.');
        $limit=intdiv(ordinaryQuotaLimit($person),3);$calendar=new WorkCalendar(isOfficialWorker($person));$days=[];
        foreach($slots as $slot){ensure(empty($slot['is_full_day']),'El compensatorio por acto administrativo admite únicamente la modalidad por horas.');$days[$slot['date']][]=$slot;}
        foreach($days as $date=>$daySlots){
            ensure(array_sum(array_column($daySlots,'minutes'))<=$limit,'El compensatorio no puede superar '.hours($limit).' en la fecha '.$date.'.');
            $periods=$schedules===null?$calendar->periods($date):($schedules[$date]??[]);
            ensure($periods!==[],'La fecha '.$date.' no tiene jornada laboral válida.');
            usort($daySlots,fn($a,$b)=>strcmp($a['start_time'],$b['start_time']));$previousEnd=null;
            foreach($daySlots as $slot){
                $a=$slot['start_time'];$b=$slot['end_time'];
                ensure($a>=$periods[0][0]&&$b<=$periods[count($periods)-1][1]&&$b>$a,'El disfrute debe estar dentro de la jornada laboral aplicable al '.$date.'.');
                ensure($previousEnd===null||$a>=$previousEnd,'Las franjas del compensatorio no pueden superponerse.');$previousEnd=$b;
                $minutes=0;foreach($periods as [$from,$to])if(max($a,$from)<min($b,$to))$minutes+=(int)((strtotime('2000-01-01 '.min($b,$to))-strtotime('2000-01-01 '.max($a,$from)))/60);
                ensure($minutes>0&&$minutes===(int)$slot['minutes'],'El tiempo solicitado no coincide con las franjas de la jornada laboral.');
            }
        }
    }
    public function act(array $u,array $input,array $files): int {
        requirePermission($u,'act.create');
        return atomic(function() use($u,$input,$files) {
            $origin=$input['origin']??'';
            ensure(in_array($origin,['supplementary','bicycle'],true),'Seleccione el origen de las horas: tiempo suplementario o bici usuario.');
            $number=trim($input['number']??''); $issued=$input['issued_on']??''; $expires=$input['expires_on']??'';
            ensure($number!=='' && mb_strlen($number)<=120,'Indique el número del acto (hasta 120 caracteres).');
            ensure(validDate($issued)&&validDate($expires)&&$issued<=$expires && $issued<=date('Y-m-d') && $expires>=date('Y-m-d'),'Revise las fechas de expedición y vencimiento.');
            ensure(count($files)>=1,'Adjunte el acto administrativo.');
            $id=insert('acts',['origin'=>$origin,'user_id'=>$u['id'],'number'=>$number,'issued_on'=>$issued,'expires_on'=>$expires,'granted_minutes'=>self::hourInput($input['hours']??''),'created_at'=>now()]);
            saveUploads($files,(int)$u['id'],null,$id);
            event((int)$u['id'],'Acto registrado','Acto '.$id.' · '.$number.' · '.actOriginLabel($origin));
            foreach (rows('SELECT * FROM user_profiles WHERE active=1') as $admin) if (hasRole($admin,'payroll') && $admin['id']!==$u['id']) notify((int)$admin['id'],'Acto administrativo por revisar','Hay un acto administrativo pendiente de validación por Nómina.');
            return $id;
        });
    }
    public function reviewAct(array $admin,int $id,string $decision,string $comment): void {
        authorizeAction($admin,'review_act',['decision'=>$decision]);
        $current=row('SELECT * FROM user_profiles WHERE id=? AND active=1',[$admin['id']]);
        ensure($current!==null && (hasRole($current,'payroll')||isSuperadmin($current)),'La validación de actos administrativos requiere el rol de Nómina.');
        atomic(function() use($admin,$id,$decision,$comment) {
            $act=row('SELECT * FROM acts WHERE id=?',[$id]);
            ensure($act && $act['status']==='pending','El acto ya fue revisado o no existe.');
            ensure((int)$act['user_id']!==(int)$admin['id'],'No puede aprobar su propio acto. Debe revisarlo otro usuario de Nómina.');
            ensure(in_array($decision,['approved','rejected'],true),'Decisión no válida.');
            ensure(mb_strlen(trim($comment))>=5,'Registre una observación de la revisión.');
            ensure($decision!=='approved'||$act['expires_on']>=date('Y-m-d'),'No se puede aprobar un acto vencido.');
            run('UPDATE acts SET status=?,reviewed_by=?,reviewed_at=?,comment=? WHERE id=?',[$decision,$admin['id'],now(),$comment,$id]);
            event((int)$admin['id'],'Acto '.statusLabel($decision),'Acto '.$id.' · '.$comment);
            notifyTemplate((int)$act['user_id'],$decision==='approved'?'act_approved':'act_rejected',['{resolucion}'=>$act['number']]);
            captureBalances((int)$act['user_id']);
        });
    }
    public function review(array $actor,int $id,string $decision,string $comment,string $exceptionReason='',string $electoralReview=''): void {
        $this->reviewStep($actor,$id,$decision,$comment,null,$exceptionReason,$electoralReview);
    }
    private function reviewStep(array $actor,int $id,string $decision,string $comment,?int $bulkApprovalId=null,string $exceptionReason='',string $electoralReview=''): void {
        authorizeAction($actor,'review',['decision'=>$decision]);
        atomic(function() use($actor,$id,$decision,$comment,$bulkApprovalId,$exceptionReason,$electoralReview) {
            $r=row('SELECT * FROM requests WHERE id=?',[$id]);
            if($r)ensureVisibleRequest($r);
            ensure($r && $r['status']==='pending','La solicitud no está pendiente de aprobación.');
            $step=row("SELECT * FROM approvals WHERE request_id=? AND revision=? AND status='waiting' ORDER BY step LIMIT 1",[$id,$r['revision']]);
            ensure($step && (int)$step['assigned_user_id']===(int)$actor['id'] && hasRole($actor,$step['role']) && (int)$r['user_id']!==(int)$actor['id'],'No le corresponde revisar esta etapa.');
            $currentActor=row('SELECT * FROM user_profiles WHERE id=? AND active=1',[$actor['id']]);
            ensure($currentActor!==null && hasRole($currentActor,$step['role']),'Su cuenta debe estar activa y conservar el rol de la etapa pendiente.');
            if ($step['designation_id']) {
                $assignment=row('SELECT * FROM designations WHERE id=?',[$step['designation_id']]);
                ensure($assignment && $assignment['start_date']<=date('Y-m-d') && in_array((int)$actor['id'],[(int)$assignment['user_id'],(int)$assignment['alternate_id']],true),'La designación todavía no ha comenzado o no le corresponde.');
            }
            if ($bulkApprovalId!==null) {
                ensure((int)$step['id']===$bulkApprovalId,'La etapa cambió o ya fue revisada. Actualice la bandeja.');
                ensure(in_array($step['role'],['manager','subsecretary'],true),'La aprobación masiva solo está disponible para jefe inmediato y subsecretario.');
                $currentActor=row('SELECT * FROM user_profiles WHERE id=? AND active=1',[$actor['id']]);
                ensure($currentActor!==null && hasRole($currentActor,$step['role']),'Su rol de aprobación cambió. Actualice la sesión.');
            }
            ensure(in_array($decision,['approved','returned','rejected'],true),'Decisión no válida.');
            ensure(mb_strlen($comment)<=3000,'La observación no puede superar 3.000 caracteres.');
            if ($decision!=='approved') ensure(mb_strlen(trim($comment))>=5,'Explique el motivo de la devolución o rechazo.');
            if ($decision==='approved') {
                $exceptional=$this->validateApproval($r,$exceptionReason);
                if ($exceptional) $comment='Aprobación excepcional durante el disfrute. Motivo: '.trim($exceptionReason).($comment!==''?' · Observación: '.$comment:'');
                $category=row('SELECT slug FROM categories WHERE id=?',[$r['category_id']]);
                if(($category['slug']==='sufragar' || ($category['slug']==='jurado' && (json_decode($r['snapshot'],true)['jury_role']??'')!=='clavero')) && ElectoralCertificate::needsManual($r)) {
                    ensure(mb_strlen(trim($electoralReview))>=10 && mb_strlen(trim($electoralReview))<=1500,'Revise manualmente el certificado electoral y registre para esta solicitud la verificación de cédula, fecha de elecciones y plazo aplicable de 30 días calendario o 45 días hábiles (entre 10 y 1.500 caracteres).');
                    $comment='Revisión manual del certificado electoral: '.trim($electoralReview).($comment!==''?' · '.$comment:'');
                }
            }
            run('UPDATE approvals SET status=?,acted_by=?,acted_at=?,comment=? WHERE id=?',[$decision,$actor['id'],now(),$comment,$step['id']]);
            $next=row("SELECT * FROM approvals WHERE request_id=? AND revision=? AND status='waiting' ORDER BY step LIMIT 1",[$id,$r['revision']]);
            $status=$decision==='approved'?($next?'pending':'approved'):$decision;
            if ($status==='approved') {
                run("UPDATE allocations SET state='consumed' WHERE request_id=?",[$id]);
            }
            if ($status==='rejected') run("UPDATE allocations SET state='released',returned_minutes=minutes WHERE request_id=?",[$id]);
            if (in_array($status,['rejected','returned'],true)) run("UPDATE approvals SET status='skipped' WHERE request_id=? AND revision=? AND status='waiting'",[$id,$r['revision']]);
            run('UPDATE requests SET status=?,updated_at=? WHERE id=?',[$status,now(),$id]);
            event((int)$actor['id'],'Revisión: '.statusLabel($decision),roleLabel($step['role']).($bulkApprovalId!==null?' · Aprobación masiva':'').' · '.$comment,$id);
            $mailEvent=match($status){'approved'=>'request_approved','returned'=>'request_returned','rejected'=>'request_rejected',default=>'manager_approved'};
            notifyTemplate((int)$r['user_id'],$mailEvent,['{radicado}'=>'TH-'.str_pad((string)$id,6,'0',STR_PAD_LEFT)],$status==='approved'?legalizationNotice($category['slug']??''):'');
            if ($decision==='approved' && $next) notify((int)$next['assigned_user_id'],'Solicitud pendiente TH-'.$id,'La etapa anterior fue aprobada. Puede revisar la solicitud.'.((($category['slug']??'')==='sufragar' || (($category['slug']??'')==='jurado' && (json_decode($r['snapshot'],true)['jury_role']??'')!=='clavero')) && ElectoralCertificate::needsManual($r)?' ATENCIÓN: revisión manual obligatoria del certificado electoral.':''));
            captureBalances((int)$r['user_id']);
        });
    }
    public function periodState(int $id,?DateTimeImmutable $clock=null): string {
        $clock??=new DateTimeImmutable();
        $bounds=row("SELECT MIN(COALESCE(start_at,CONCAT(date,' ',start_time,':00'))) first_start,MAX(COALESCE(end_at,CONCAT(date,' ',end_time,':00'))) last_end FROM request_slots WHERE request_id=?",[$id]);
        if (!$bounds['first_start'] || !$bounds['last_end']) return 'missing';
        if (new DateTimeImmutable($bounds['last_end'])<=$clock) return 'ended';
        return new DateTimeImmutable($bounds['first_start'])<=$clock?'ongoing':'future';
    }
    private function validateApproval(array $request,string $exceptionReason): bool {
        $id=(int)$request['id'];
        $first=row('SELECT * FROM request_slots WHERE request_id=? ORDER BY date,start_time LIMIT 1',[$id]);
        ensure($first!==null,'La solicitud no tiene fechas de disfrute. Devuélvala para corregir.');
        $state=$this->periodState($id);
        ensure($state!=='ended','El periodo de disfrute ya terminó. No se permite aprobar periodos completamente terminados.');
        if ($state==='ongoing') ensure(mb_strlen(trim($exceptionReason))>=10 && mb_strlen(trim($exceptionReason))<=2500,'El disfrute ya comenzó. Registre una justificación de aprobación excepcional entre 10 y 2.500 caracteres para esta solicitud.');
        $category=row('SELECT * FROM categories WHERE id=?',[$request['category_id']]);
        ensure($category!==null,'El tipo de solicitud ya no está disponible.');
        if($category['slug']==='jurado') {
            ensure(in_array(json_decode($request['snapshot'],true)['jury_role']??'', ['jurado','clavero'],true),'Falta clasificar la solicitud como jurado o clavero. Devuélvala para corregir.');
            $jurySlots=rows('SELECT * FROM request_slots WHERE request_id=?',[$id]);
            ensure(count($jurySlots)===1 && (int)$jurySlots[0]['is_full_day']===1 && $this->calendar->isBusinessDay($jurySlots[0]['date']),'Clavero o jurado exige una única jornada completa. Devuelva la solicitud para corregir.');
        }
        if(in_array($category['slug'],['sufragar','jurado'],true) && !ElectoralCertificate::needsManual($request)) {
            $snapshot=json_decode($request['snapshot'],true,512,JSON_THROW_ON_ERROR);
            $checked=ElectoralCertificate::validate($snapshot['electoral_check'],(string)$snapshot['identification'],rows('SELECT * FROM request_slots WHERE request_id=?',[$id]));
            ensure($checked['status']==='verified','La lectura electoral guardada no es concluyente. Devuelva la solicitud para revisar el soporte.');
            $hashes=array_column(rows('SELECT sha256 FROM attachments WHERE request_id=?',[$id]),'sha256');
            foreach($checked['documents'] as $document) if($document['recognized']) ensure(in_array($document['sha256'],$hashes,true),'Falta el soporte que se utilizó para validar el certificado electoral. Devuelva la solicitud para corregir.');
        }
        if($category['slug']==='cumpleanos') {
            $birthdaySnapshot=json_decode($request['snapshot'],true,512,JSON_THROW_ON_ERROR);
            $birthdayBirth=$birthdaySnapshot['birth_date']??'';
            if(!$birthdayBirth)$birthdayBirth=row('SELECT birth_date FROM persons WHERE id=?',[$request['user_id']])['birth_date']??'';
            AnnualLeave::validateBirthdayDates($birthdayBirth,(int)$request['birthday_year'],rows('SELECT date FROM request_slots WHERE request_id=?',[$id]));
        }
        $quotaSnapshot=$category['slug']==='ordinario'?json_decode($request['snapshot'],true):[];
        $medical=($quotaSnapshot['medical_appointment']??false)===true;
        if ($medical || (int)$category['supports_required']===1) ensure(row('SELECT id FROM attachments WHERE request_id=? LIMIT 1',[$id])!==null,'Falta el soporte obligatorio. Devuelva la solicitud para adjuntarlo.');
        if ($category['slug']!=='cumpleanos' && $category['max_minutes']!==null && (int)$category['policy_confirmed']===1) ensure((int)$request['total_minutes']<=(int)$category['max_minutes'],'La duración supera el límite vigente del tipo de solicitud.');
        if ($category['slug']==='ordinario' && !$medical) {
            $quotaLimit=(int)($quotaSnapshot['ordinary_quota_minutes']??ordinaryQuotaLimit($quotaSnapshot??[]));
            foreach (rows('SELECT * FROM request_slots WHERE request_id=?',[$id]) as $slot) foreach($this->slotSemesters($slot) as $semester=>$minutes) ensure($this->quota((int)$request['user_id'],$semester)<=$quotaLimit,'La solicitud excede el cupo semestral de Ordinario-Remunerado.');
        }
        if ($category['slug']==='acto') {
            $snapshot=json_decode($request['snapshot'],true,512,JSON_THROW_ON_ERROR);
            $actSlots=rows('SELECT * FROM request_slots WHERE request_id=? ORDER BY date,start_time',[$id]);
            $workdays=$snapshot['act_workdays']??(isset($snapshot['act_workday']['date'])?[$snapshot['act_workday']['date']=>$snapshot['act_workday']['periods']]:null);
            $this->validateActWorkday($actSlots,$snapshot,$workdays);
            ensure(array_sum(array_column($actSlots,'minutes'))===(int)$request['total_minutes'],'La duración del compensatorio no coincide con sus franjas.');
            $allocations=rows('SELECT a.*,x.status act_status,x.issued_on,x.expires_on,x.granted_minutes,x.user_id act_owner,x.number FROM allocations a JOIN acts x ON x.id=a.act_id WHERE a.request_id=?',[$id]);
            ensure(array_sum(array_column($allocations,'minutes'))===(int)$request['total_minutes'],'La reserva de los actos no coincide con el tiempo solicitado.');
            $last=row('SELECT MAX(COALESCE(end_at,CONCAT(date,\' \',end_time,\':00\'))) last_end FROM request_slots WHERE request_id=?',[$id])['last_end'];
            foreach($allocations as $allocation) {
                ensure($allocation['state']==='reserved' && $allocation['act_status']==='approved' && (int)$allocation['act_owner']===(int)$request['user_id'],'El acto no está aprobado o su reserva ya no está disponible.');
                ensure($allocation['issued_on']<=$first['date'] && $allocation['expires_on']>=date('Y-m-d') && $allocation['expires_on']>=date('Y-m-d',strtotime($last)-1),'El acto '.$allocation['number'].' no está vigente para las fechas solicitadas.');
                ensure($this->available(['id'=>$allocation['act_id'],'granted_minutes'=>$allocation['granted_minutes']])>=0,'El acto '.$allocation['number'].' no tiene saldo suficiente para las reservas.');
            }
        }
        return $state==='ongoing';
    }
    public function approveMany(array $actor,array $approvalIds,string $comment='',array $exceptionReasons=[],array $electoralReviews=[]): array {
        authorizeAction($actor,'approve_bulk');
        ensure(hasRole($actor,'manager') || hasRole($actor,'subsecretary'),'La aprobación masiva requiere rol de jefe inmediato o subsecretario.');
        ensure(count($approvalIds)>0 && count($approvalIds)<=100,'Seleccione entre una y 100 solicitudes.');
        $ids=[];
        foreach ($approvalIds as $value) {
            ensure((is_int($value)||is_string($value)) && filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])!==false,'La selección contiene una etapa no válida.');
            $ids[]=(int)$value;
        }
        $comment=trim($comment);ensure(mb_strlen($comment)<=3000,'La observación no puede superar 3.000 caracteres.');
        $result=['approved'=>[],'failed'=>[]];$seenRequests=[];
        foreach (array_unique($ids) as $approvalId) {
            $requestId=null;
            try {
                $selected=row('SELECT request_id FROM approvals WHERE id=? AND assigned_user_id=?',[$approvalId,$actor['id']]);
                ensure($selected!==null,'La etapa no existe o ya no está asignada a su usuario.');
                $requestId=(int)$selected['request_id'];
                ensure(!isset($seenRequests[$requestId]),'Solo puede aprobar una etapa por solicitud en cada lote.');
                $seenRequests[$requestId]=true;
                $reason=$exceptionReasons[$requestId]??'';
                ensure(is_string($reason),'La justificación excepcional de esta solicitud no es válida.');
                $electoralReview=$electoralReviews[$requestId]??'';
                ensure(is_string($electoralReview),'La revisión manual del certificado electoral no es válida.');
                $this->reviewStep($actor,$requestId,'approved',$comment,$approvalId,$reason,$electoralReview);
                $result['approved'][]=$requestId;
            } catch (DomainException $e) {
                $result['failed'][]=['approval_id'=>$approvalId,'request_id'=>$requestId,'message'=>$e->getMessage()];
            } catch (Throwable $e) {
                error_log((string)$e);
                $result['failed'][]=['approval_id'=>$approvalId,'request_id'=>$requestId,'message'=>'No se pudo guardar la aprobación. Intente nuevamente.'];
            }
        }
        return $result;
    }
    public function cancel(array $actor,int $id,string $reason): void {
        requirePermission($actor,'request.cancel');
        atomic(function() use($actor,$id,$reason) {
            $r=row('SELECT * FROM requests WHERE id=?',[$id]);
            if($r)ensureVisibleRequest($r);
            ensure($r && (int)$r['user_id']===(int)$actor['id'],'No puede cancelar esta solicitud.');
            ensure(in_array($r['status'],['pending','returned','approved'],true),'La solicitud no admite cancelación en su estado actual.');
            ensure($this->periodState($id)!=='ended','El periodo de disfrute ya terminó en todas las fechas. No se permite cancelar esta solicitud.');
            ensure(mb_strlen(trim($reason))>=5,'Explique el motivo de la cancelación.');
            if ($r['status']==='approved') {
                $this->approver('subsecretary',$actor);
                run("UPDATE requests SET status='cancel_pending',cancellation_reason=?,cancellation_assignee_id=?,updated_at=? WHERE id=?",[$reason,$this->approver('subsecretary',$actor),now(),$id]);
                notify($this->approver('subsecretary',$actor),'Cancelación por revisar TH-'.$id,$reason);
            } else {
                run("UPDATE requests SET status='cancelled',cancellation_reason=?,cancelled_at=?,updated_at=? WHERE id=?",[$reason,now(),now(),$id]);
                run("UPDATE allocations SET state='released',returned_minutes=minutes WHERE request_id=?",[$id]);
                run("UPDATE approvals SET status='skipped' WHERE request_id=? AND status='waiting'",[$id]);
            }
            event((int)$actor['id'],'Cancelación solicitada',$reason,$id);
            captureBalances((int)$actor['id']);
        });
    }
    public function reviewCancellation(array $actor,int $id,bool $approve,string $comment,?DateTimeImmutable $clock=null): void {
        requirePermission($actor,'request.cancel_review');
        $clock??=new DateTimeImmutable();
        atomic(function() use($actor,$id,$approve,$comment,$clock) {
            $r=row('SELECT * FROM requests WHERE id=?',[$id]);
            if($r)ensureVisibleRequest($r);
            ensure($r && $r['status']==='cancel_pending','No hay una cancelación pendiente.');
            $owner=row('SELECT * FROM user_profiles WHERE id=?',[$r['user_id']]);
            ensure((int)$actor['id']===(int)$r['cancellation_assignee_id'] && hasRole($actor,'subsecretary'),'Solo el subsecretario asignado al solicitar la cancelación puede resolverla.');
            ensure(mb_strlen(trim($comment))>=5,'Registre el motivo de su decisión.');
            if ($approve) {
                $used=0; foreach (rows('SELECT * FROM request_slots WHERE request_id=?',[$id]) as $s) $used+=$this->consumedSlot($s,$clock->format('Y-m-d H:i:s'));
                // Se distribuye el tiempo ya disfrutado por el orden de asignación de los actos.
                foreach (rows('SELECT * FROM allocations WHERE request_id=? ORDER BY id',[$id]) as $a) {
                    $consumed=min($used,(int)$a['minutes']); $used-=$consumed;
                    run("UPDATE allocations SET state='consumed',returned_minutes=? WHERE id=?",[(int)$a['minutes']-$consumed,$a['id']]);
                }
                run("UPDATE requests SET status='cancelled',cancelled_at=?,updated_at=? WHERE id=?",[$clock->format('Y-m-d H:i:s'),now(),$id]);
            } else run("UPDATE requests SET status='approved',updated_at=? WHERE id=?",[now(),$id]);
            event((int)$actor['id'],$approve?'Cancelación autorizada':'Cancelación denegada',$comment,$id);
            notify((int)$r['user_id'],'Resolución de cancelación TH-'.$id,($approve?'Cancelación autorizada; se reintegró únicamente el tiempo no disfrutado.':'La solicitud conserva su aprobación.').' '.$comment);
            captureBalances((int)$r['user_id']);
        });
    }
    public function refreshAssignments(int $admin): void {
        foreach (rows("SELECT a.*,r.user_id FROM approvals a JOIN requests r ON r.id=a.request_id WHERE a.status='waiting' AND r.status='pending' AND a.revision=r.revision") as $a) {
            if (in_array($a['role'],['manager','subsecretary'],true)) continue; // Cada radicación conserva sus responsables, incluso tras el relevo.
            $owner=row('SELECT * FROM user_profiles WHERE id=?',[$a['user_id']]); $new=$this->approver($a['role'],$owner);
            if ($new!==(int)$a['assigned_user_id']) {
                run('UPDATE approvals SET assigned_user_id=? WHERE id=?',[$new,$a['id']]);
                event($admin,'Aprobador actualizado','Etapa '.roleLabel($a['role']).' · '.$a['assigned_user_id'].' → '.$new,(int)$a['request_id']);
                notify($new,'Asignación actualizada TH-'.$a['request_id'],'Se le asignó una etapa pendiente de aprobación.');
            }
        }
    }
}
