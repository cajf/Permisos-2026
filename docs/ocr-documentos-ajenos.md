# Bloqueo de documentos ajenos al soporte electoral

En Sufragar y Jurado se conserva el circuito de Tesseract y segunda etapa PP-OCR, los límites, el recorte de campos y la caché de lecturas. La nueva clasificación utiliza únicamente texto ya leído con confianza de al menos 80; no añade llamadas a motores.

Se bloquea si hay texto legible suficiente sin indicios del certificado requerido y ningún adjunto aporta esos indicios ni un certificado reconocido. Ya no depende de reconocer el título de un documento ajeno. Texto suficiente significa al menos 20 palabras alfabéticas y 100 caracteres sin espacios, con confianza mínima 80, en una misma lectura de página. No se suman reintentos para alcanzar el umbral. Los títulos ajenos reconocidos expresamente conservan el bloqueo incluso en textos cortos. No se almacena el texto completo como parte de esta clasificación.

La ausencia de texto suficiente o un fallo técnico sin lectura concluyente conservan la revisión manual. También se conserva cuando hay indicios del tipo requerido, pero faltan datos. Sufragar requiere referencia electoral junto con certificado, constancia o Registraduría; Jurado requiere referencia a jurado junto con certificado, constancia, Registraduría o prestación del servicio. Mencionar únicamente elecciones no basta. Un certificado reconocido o parcial acompañado de otro soporte no se rechaza solo por el anexo. Una página vacía no elude un bloqueo concluyente de otro soporte. Las inconsistencias de cédula y plazo conservan sus bloqueos. Clavero no cambia. La clasificación no verifica autenticidad ni garantiza detectar cualquier documento adulterado.

El control se ejecuta al registrar o corregir y durante la validación electoral de aprobación. La caché mantiene su mecanismo de invalidación por versión del código.

También se identifican informes de información presupuestal y bancaria. Las referencias electorales se buscan como palabras completas: «seleccione» o «seleccionar» no son referencias a elecciones.

Pruebas: 46 comprobaciones en `tests/electoral-document-types.php`, incluidas ambas modalidades, documentos genéricos, baja confianza, certificado parcial, anexos y página vacía. Las muestras reales aportadas para diagnóstico y sus datos no se incorporan al repositorio ni se envían a servicios externos.
