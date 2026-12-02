# Bloqueo de documentos ajenos al soporte electoral

En Sufragar y Jurado se conserva el circuito de Tesseract y segunda etapa PP-OCR, los límites, el recorte de campos y la caché de lecturas. La nueva clasificación utiliza únicamente texto ya leído con confianza de al menos 80; no añade llamadas a motores.

Se bloquea cuando todas las páginas procesadas están identificadas expresamente como documentos ajenos, sin indicios electorales ni un certificado reconocido. Se reconocen títulos de certificados o constancias laborales, certificados de estudios, historias clínicas, facturas electrónicas o de venta y registros civiles de nacimiento, matrimonio o defunción. No se conserva el texto completo de esos documentos como parte de esta clasificación.

Una página inconclusa, un título no identificado, indicios electorales parciales o ausencia de lectura conservan la revisión manual obligatoria. Esta clasificación conservadora no detecta cualquier documento ajeno posible. Un certificado reconocido acompañado de otro soporte no se rechaza solo por ese anexo. Las inconsistencias de cédula y plazo conservan sus bloqueos existentes. Clavero no cambia.

El control se ejecuta al registrar o corregir y durante la validación electoral de aprobación. La caché mantiene su mecanismo de invalidación por versión del código.

Pruebas: 23 casos en `tests/electoral-document-types.php`; lectura OCR real de certificado laboral ficticio y reutilización de su lectura comprobadas localmente.
