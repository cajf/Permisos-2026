# Fecha de disfrute de Cumpleaños

Se admite radicar antes del cumpleaños. Todas las fechas de disfrute deben ser iguales o posteriores al cumpleaños de la vigencia elegida. El plazo termina el 31 de diciembre, excepto para nacidos en diciembre, que pueden disfrutar hasta el 30 de enero siguiente con cargo a la vigencia original.

El formulario delimita el calendario según la vigencia. El servidor verifica la regla al registrar o corregir y también al aprobar, incluida la aprobación masiva. Las solicitudes nuevas conservan la fecha de nacimiento utilizada en su registro; las anteriores sin ese dato histórico se verifican contra la persona registrada. No se cambian automáticamente solicitudes ya aprobadas.

Los nacimientos del 29 de febrero tienen como primera fecha del intervalo el 1 de marzo en años no bisiestos. Se conservan las demás validaciones de días laborables, cupos y soportes.

Verificación: `tests/annual-leave.php`, con base MySQL aislada.
