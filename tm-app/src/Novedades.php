<?php
declare(strict_types=1);

namespace TM;

/**
 * Control de versiones del tablero: qué se fue sumando en cada versión (campanita de arriba a la derecha).
 * Para una versión nueva, agregar una entrada AL PRINCIPIO de LISTA.
 */
final class Novedades
{
    /** [versión, fecha (Y-m-d), título, [ítems]] — la más nueva primero. */
    public const LISTA = [
        ['1.83', '2027-01-01', 'Campanita con vencimientos y actividad del equipo', [
            'La campanita tiene tres pestañas: «Novedades» (las del sistema, como hasta ahora), «Vencimientos» y «Actividad».',
            'Vencimientos: lo que vence hoy y lo vencido sin cerrar (impuestos y tareas de sueldos del mes actual y el anterior), con el responsable. Cada uno lleva a la ficha del cliente. El número rojo sobre la campanita es la cantidad.',
            'Actividad: lo que cerró a mano cada persona del estudio en los últimos 7 días, con quién y cuándo. El punto rojo avisa cuando hay cierres de otros que todavía no viste.',
        ]],
        ['1.82', '2027-01-01', 'Evolución semanal por WhatsApp', [
            'En la ficha del cliente, en «Evolución de facturación por mail», está «Compartir por WhatsApp» (app de la PC o WhatsApp Web): manda lo mismo que el mail de la última semana.',
            'En el celular, el mail de evolución semanal y el resumen impositivo del portal entran en la pantalla sin scroll horizontal (en el resumen se ocultan los centavos en pantallas chicas; el PDF los mantiene).',
            'También en Evolución de facturación: el menú de WhatsApp ofrece «Resumen de la última semana (igual que el mail)» o «PDF de lo que estás viendo».',
            'El mensaje es corto: «Hola …, te compartimos la evolución de tu facturación de la semana del … La podés ver acá: [link]». El link abre la misma pieza del mail como página (cifras, gráficos y acumulado del año), muestra la vista previa con el logo y vence a los 30 días. Sigue con «válido hasta el …» y el link al portal. El del PDF de la pantalla usa el mismo formato.',
        ]],
        ['1.81', '2027-01-01', 'PDF de evolución por semana: segunda hoja con la posición anual', [
            'El PDF de Evolución de facturación agrupado por semana suma una segunda hoja: «Posición anual», de enero al mes anterior al del reporte, con los mismos totales, IVA, gráfico y tabla, mes por mes. En enero no aparece; en febrero muestra enero completo.',
            'Va en «Exportar PDF», en «Compartir por email» y en el link de WhatsApp.',
        ]],
        ['1.80', '2026-12-31', 'Evolución por mail: posición anual', [
            'Debajo de la semana, el mail trae un recuadro chico con el acumulado del año (meses completos hasta el mes anterior: ventas y compras brutas y posición de IVA para responsables inscriptos; ventas y compras para el resto) y el link «Ver mes a mes (PDF)», que abre la evolución mensual del año sin ingresar al portal.',
            'En enero no aparece; en febrero muestra enero completo; en marzo, enero y febrero, y así.',
        ]],
        ['1.79', '2026-12-31', 'Evolución de facturación: compartir por email y WhatsApp', [
            'En Evolución de facturación, al lado de «Exportar PDF»: «Compartir por WhatsApp» (app de la PC o WhatsApp Web, con el mensaje y un link al PDF que vence a los 30 días) y «Compartir por email» (manda el PDF adjunto a los mails del cliente).',
            'Debajo de los totales se agregaron IVA ventas, IVA compras y Diferencia IVA (responsables inscriptos, cuando se ve Neto o Total; con IVA ya están arriba).',
            'Lo que se comparte es lo que se está viendo: por mes, por semana o rango, ventas, compras o ambas, IVA, neto o total.',
        ]],
        ['1.78', '2026-12-31', 'Reportes estudio: tandas por cliente', [
            'Reportes estudio tiene dos vistas: «Obligaciones y tareas» (la de antes) y «Tandas por cliente».',
            'Tandas por cliente: para el mes elegido, cada cliente con sus tandas 1, 1.1 (junio y diciembre), 2, 3 y 4 como Completa (con la fecha y quién la envió), Pendiente o Atrasada, y cuántas tiene completas.',
            'Arriba: clientes con todo enviado, con tandas pendientes o atrasadas, y el avance de cada tanda. Filtros por mes, cliente y estado, y «Exportar a Excel».',
        ]],
        ['1.77', '2026-12-31', 'Copia oculta de los mails a clientes', [
            'En Clientes y usuarios › Envío de mails hay un campo «Copia oculta (CCO)»: a esa dirección le llega una copia de cada mail que sale a los clientes (reportes, cierres, DDJJ y VEP, recibos, evolución, honorarios). El cliente no la ve.',
            'No se copian los mails de acceso al portal (invitaciones y links para ingresar). Vacío = desactivado.',
        ]],
        ['1.76', '2026-12-30', 'Tanda 4: compartir el resumen por WhatsApp', [
            'Tanda 4 en la ficha: «Enviar cierre por mail» manda el resumen con el PDF a ese cliente y deja la tanda como enviada; además se puede mandar por WhatsApp. El link al cierre de todos los clientes sigue abajo.',
            'En la ficha del cliente, en la tanda 4 (resumen impositivo del mes), al lado de «Ver PDF» está «Compartir por WhatsApp» con dos opciones: la app de WhatsApp de la PC o WhatsApp Web. Abre el chat con el mensaje y el link al PDF (vence a los 30 días).',
        ]],
        ['1.75', '2026-12-30', 'Compartir el resumen por WhatsApp', [
            'En el resumen del cliente, al lado de «Descargar PDF», está «Compartir por WhatsApp» con tres opciones:',
            '«Enviar el PDF»: abre el Compartir de Windows con el PDF adjunto; elegís WhatsApp (la app de la PC) y el chat o grupo del cliente.',
            '«Mandar el link · WhatsApp de la PC» o «· WhatsApp Web»: abre WhatsApp con el mensaje y un link al PDF que el cliente abre sin ingresar al portal. El link va firmado y vence a los 30 días.',
            'El link muestra en WhatsApp la vista previa con el logo del estudio y «Resumen impositivo · cierre de …», y al tocarlo abre directo el PDF (desde ahí se descarga o imprime). El mensaje dice hasta cuándo vale el link y recuerda el portal.',
        ]],
        ['1.74', '2026-12-30', 'Mail de honorarios', [
            'En Honorarios se cargan una vez el día de vencimiento y los datos bancarios (titular, CUIT, banco, CBU / CVU y alias), más un texto opcional.',
            'Cada cliente tiene un botón «Enviar» (y en su cuenta corriente, «Enviarme una prueba»). El mail lleva el honorario del mes, los cargos extra, lo de los clientes incluidos en su fee y el saldo anterior (deuda o a favor), con el total a pagar, el vencimiento y los datos para transferir.',
            'Recibos de sueldo: si un recibo quedó ignorado por la carpeta (p. ej. faltaba la del año) y se lo mueve a … / Sueldos / AAAA / MM-Mes, la próxima sincronización lo vuelve a leer. El aviso ahora dice si falta el cliente o el año / mes.',
            '«Enviar mails de honorarios» los manda juntos a todos los que tienen algo a pagar, todavía no lo recibieron este mes y no tienen el fee pagado. Cada envío queda registrado («enviado dd/mm»).',
        ]],
        ['1.73', '2026-12-30', 'Mail de recibos de sueldo', [
            'Asunto: «Recibos de sueldo · diciembre 2026 - RAZÓN SOCIAL».',
            'Cuerpo: «Hola <cliente>, Compartimos los recibos de sueldo período diciembre 2026.»',
            'Si el mail también lleva DDJJ o VEP, el renglón de recibos dice «Además, compartimos los recibos de sueldo período …». Los recibos SAC no cambian.',
        ]],
        ['1.72', '2026-12-30', 'Calendario: solo lo pendiente', [
            'En el calendario del panel cada día muestra solo lo que falta: si un día tiene 4 recibos y se cerraron los 4, desaparece; si hay 4 autónomos y se cerraron 3, queda «Autónomos 1».',
            'Un día con todo cerrado muestra un ✓ verde. Tocando el día se sigue viendo el detalle completo abajo, con lo hecho y lo pendiente.',
        ]],
        ['1.71', '2026-12-30', 'Sueldos: recibos mensuales del 30 al 2', [
            'La tarea «Recibos sueldos» va del 30 del mes al 2 del mes siguiente: vence el 2 (si cae sábado o domingo, el lunes) y en el panel y en Reportes estudio se ve «desde el 30». En febrero arranca el último día del mes.',
            'Los quincenales siguen igual: novedades el 14 y recibos el 15; y las novedades mensuales, el 28.',
            'Tanda 1 (recibos): toma los recibos de la carpeta de Sueldos del mes anterior (en Envíos de enero, los de Sueldos / 2026 / 12). Ahora reconoce más formas de nombrar la carpeta del mes: «12-Dic», «12», «Diciembre», «2026-12» o «12-2026».',
        ]],
        ['1.70', '2026-12-30', 'Reportes estudio (solo administradores)', [
            'Nueva sección «Reportes estudio» en el menú de arriba, visible solo para administradores.',
            'Lista todas las obligaciones y tareas del estudio (impuestos y sueldos) con vencimiento en el rango elegido: cliente, período, responsable, estado y fecha de cierre, o si sigue pendiente.',
            'Filtros por fechas (con atajos: este mes, mes anterior, mes que viene, últimos 3 meses), cliente, responsable, impuesto o tarea y estado (hechas, pendientes, vencidas sin cerrar).',
            'Totales arriba, resumen por responsable abajo y botón «Exportar a Excel».',
        ]],
        ['1.69', '2026-12-30', 'Sueldos: recibos mensuales el 30', [
            'Calendario de sueldos: quincenales, novedades el 14 y recibos el 15; mensuales, novedades el 28 y recibos el 30 (en febrero, el último día del mes).',
            'Si cae sábado o domingo, las novedades pasan al viernes anterior y los recibos al lunes siguiente, salvo que ese lunes sea del mes siguiente: ahí se adelantan al viernes. Nunca se pasan al mes siguiente.',
            'Recibos quincenales: CUIL-1.pdf (1ª quincena) y CUIL-2.pdf (2ª quincena) en Sueldos / año / mes. Se leen como recibos de haberes, se mandan en la tanda 1 y marcan solos «Recibos 1ª quinc.» y «Recibos sueldos» del cliente quincenal. Los mensuales siguen siendo CUIL.pdf.',
        ]],
        ['1.68', '2026-12-30', 'Sueldos en el calendario: novedades y recibos', [
            'El panel de control muestra las tareas de sueldos de los clientes con F.931: «Novedades sueldos» el 28 de cada mes y «Recibos sueldos» con límite el 2 del mes siguiente (se generan del 28 al 2).',
            'Clientes que pagan por quincena: además, «Novedades 1ª quinc.» el 14 y «Recibos 1ª quinc.» el 15.',
            'Si la fecha cae sábado o domingo, las novedades pasan al viernes anterior y los recibos al lunes siguiente.',
            'Se tildan igual que un impuesto (Recibidas / Generados). Los recibos mensuales se dan por generados solos cuando aparecen los CUIL.pdf en Sueldos / año / mes.',
            'En la ficha del cliente → Configuración → «Liquidación de sueldos» se elige Mensual, Quincenal o «No los liquida el estudio». Por defecto, mensual para quien tiene F.931.',
        ]],
        ['1.67', '2026-12-30', 'Evolución por mail: posición de IVA e IIBB', [
            '«Diferencia de IVA» pasa a llamarse «Posición IVA».',
            'Nueva fila «Posición IIBB» (responsables inscriptos): ventas brutas × alícuota. Convenio Multilateral: ventas brutas × coeficiente × alícuota de cada jurisdicción de la configuración vigente, con el detalle por jurisdicción debajo (las que no tienen alícuota cargada no suman). ARBA local: la alícuota de la última DDJJ de IIBB cargada (si declaró varias actividades, la efectiva).',
            'Nota al pie: «Números referenciales: no es una DDJJ mensual definitiva.»',
            'Asunto: «Cliente - Evolución de facturación: 21 al 27 de diciembre».',
        ]],
        ['1.66', '2026-12-30', 'Evolución por mail: texto nuevo', [
            'El mail saluda con el nombre del cliente («Hola Bocados Urbanos SRL,») y el texto queda en una línea: «Te enviamos la evolución de ventas y compras de la semana del … al …».',
            'La nota de la diferencia de IVA pasa a: «Números referenciales: no es una DDJJ mensual definitiva. Podría indicar una posible posición de IVA a pagar o IVA a favor.»',
        ]],
        ['1.65', '2026-12-30', 'Evolución por mail: tabla por conceptos y tendencia de ventas', [
            'El resumen del mail pasa a tener los conceptos en filas y dos columnas (Semana y Acumulado del mes), así se lee entero en el celular. Responsables inscriptos: ventas brutas, IVA ventas, compras brutas, IVA compras y diferencia de IVA. Monotributistas y exentos: ventas y compras.',
            'Nueva fila «Tendencia de ventas» (▲ verde / ▼ rojo): la semana contra la semana anterior y el acumulado del mes contra los mismos días del mes anterior. Una semana recortada por el fin de mes no se compara.',
        ]],
        ['1.64', '2026-12-30', 'Evolución por mail: semanas que no cruzan de mes y sin resumen mensual', [
            'La semana informada nunca se mezcla con el mes siguiente: si cruza de mes, el mail trae solo la parte del mes que termina (p. ej. 28 al 31 de diciembre) con todas las semanas del mes en el gráfico. El envío siguiente arranca de 0 con el mes nuevo: sus primeros días entran en el acumulado y como primera barra (1–3 ene, 4–10 ene…).',
            'Se quitó el resumen mensual y el gráfico de 12 meses: el mes cerrado lo cubre el reporte con todos los impuestos que manda el estudio.',
            'La diferencia de IVA y su nota solo van a responsables inscriptos (personas humanas y sociedades). Monotributistas y exentos reciben ventas y compras.',
            'La variación contra la semana anterior se muestra solo con semanas completas (una semana recortada por el fin de mes no se compara).',
        ]],
        ['1.63', '2026-12-30', 'Evolución por mail: sin PDF, semanas del mes y diferencia de IVA', [
            'El mail ya no lleva PDF adjunto: todo va en el cuerpo.',
            'El gráfico muestra las semanas del mes hasta la que se informa (en la 1ª semana, 1 barra; en la 3ª, 3). El primer lunes del mes muestra el mes que cerró completo por semanas, más los últimos 12 meses.',
            'Responsables inscriptos: la tercera columna pasa a ser la diferencia de IVA (débito − crédito), con una nota: si es positiva es un estimado del IVA a pagar sin considerar retenciones, percepciones ni saldos a favor anteriores; si es negativa, es saldo a favor. Monotributistas: diferencia entre ventas y compras.',
        ]],
        ['1.62', '2026-12-30', 'Evolución por mail: diferencia, acumulado del mes y gráfico', [
            'El mail de evolución trae en el cuerpo un resumen con ventas, compras y diferencia (ventas − compras) de la semana, con la variación de ventas contra la semana anterior.',
            'Suma el acumulado del mes en curso (del 1 al domingo). El primer lunes del mes, en su lugar, va el mes cerrado con su variación contra el mes anterior.',
            'Gráfico de barras en el mismo mail (últimas 8 semanas, y el primer lunes del mes también los últimos 12 meses). Está hecho sin imágenes, así que se ve aunque el correo bloquee las imágenes. El PDF sigue adjunto con el detalle.',
        ]],
        ['1.61', '2026-12-30', 'Evolución de facturación por mail', [
            'En la ficha del cliente (Configuración) se puede tildar «Enviarle la evolución de facturación». Todos los lunes le llega un mail con la evolución de ventas y compras de la semana anterior (PDF con las últimas 8 semanas) y la variación de ventas contra la semana previa.',
            'El primer lunes de cada mes, en el mismo mail, va también el mes anterior (PDF con los últimos 12 meses cerrados).',
            'Sale de Mis Comprobantes: espera a que se haya importado después del domingo. Si el lunes todavía no está, vuelve a probar el martes y el miércoles. Si no hay comprobantes, no se manda. Cada envío queda registrado y no se repite.',
            '«Enviarme una prueba» te manda a vos el mail que recibiría el cliente. El envío automático necesita el cron de lunes a miércoles en cPanel (tm-app/bin/envio_evolucion.php).',
        ]],
        ['1.60', '2026-12-27', 'Nuevo dominio: clientes.tmestudio.com.ar', [
            'El portal pasa a https://clientes.tmestudio.com.ar. Las direcciones viejas (tmestudio.wiz.com.ar/…), incluidos los links de acceso ya enviados por mail, redirigen solas a la nueva con la misma ruta.',
            'Los mails (cierre, envío de DDJJ y VEP, accesos) usan el dominio desde el que se trabaja, así que pasan a mostrar el nuevo.',
            'En la pantalla de ingreso, el logo del estudio lleva a https://tmestudio.com.ar.',
            'Correo: la sugerencia de casilla y servidor de envío pasa a reportes@tmestudio.com.ar / mail.tmestudio.com.ar.',
        ]],
        ['1.59', '2026-12-23', 'Envío de DDJJ y VEP según lo elegido', [
            'Enviar DDJJ y VEP (y tandas): el asunto y el mensaje se arman con lo tildado: «VEP», «DDJJ» o «DDJJ y VEP» (y recibos si van), con el total a pagar de los VEP elegidos. Si editás el asunto o el mensaje a mano, ya no se cambia.',
            'En el detalle del mail cada VEP muestra el importe y el vencimiento. Como los VEP de ARCA no traen vencimiento, se toma el del calendario según la terminación de CUIT.',
        ]],
        ['1.58', '2026-12-21', 'Calendario agrupado por terminación', [
            'Calendario de vencimientos: en vez de 10 columnas (una por terminación), se muestran los grupos de cada impuesto (p. ej. IVA: 0-1, 2-3, 4-5, 6-7, 8-9; F.931: 0-3, 4-6, 7-9; Monotributo: una sola). Cada fecha vale para todas las terminaciones de su columna. Sin scroll horizontal.',
            'La carga rápida también va por grupo. «Ver por terminación» muestra las 10 columnas si hace falta separar una.',
            'Ganancias sociedades se ve por mes de cierre («Cierre 08/2026»).',
        ]],
        ['1.57', '2026-12-21', 'Calendario 2027', [
            'Se cargó el calendario 2027 (estudiodelamo.com) por terminación de CUIT: IVA, Monotributo y recategorización, Autónomos, F.931, SICORE (mensual y 1ª quincena), Convenio Multilateral (CM03 y CM05), Ganancias y Bienes Personales personas humanas (y BP acciones), anticipos de Ganancias y BP, y Ganancias sociedades.',
            'Las fechas que ya estaban cargadas o editadas a mano no se pisan.',
            'Ganancias sociedades: el vencimiento depende del mes de cierre; cada cliente ve el de su fecha de balance (sin fecha de balance, se toma cierre en diciembre).',
        ]],
        ['1.56', '2026-12-20', 'Inicio de actividades', [
            'Nuevo dato del cliente: «Inicio de actividades», en el alta y en la ficha («Editar impuestos del cliente»). Al consultar ARCA viene sugerido con el alta más antigua de sus impuestos, si no estaba cargado.',
            'Los impuestos de períodos anteriores al inicio no generan vencimientos (ficha, panel de control, tandas, cierre y reportes). Ej.: inicio el 01/12/2026 → el primer IVA es el 12/2026, que vence en enero 2027.',
        ]],
        ['1.55', '2026-12-17', 'Deuda con ARBA en la ficha', [
            'Ficha del cliente: en los recuadros de arriba se sacó «Última DDJJ de IVA» y se agregó «Deuda con ARBA» (total del último aviso de deudas, con recargos), al lado de Deuda con ARCA y Facturado últimos 12 meses.',
        ]],
        ['1.54', '2026-12-17', 'Saldos a favor sólo si hay', [
            'Reporte mensual (resumido): la sección «Saldos a favor» sólo aparece si el cliente tiene algún saldo a favor (IVA, IIBB ARBA o Cuentas Tributarias). Antes, a los responsables inscriptos sin saldo les mostraba una fila «IVA -».',
        ]],
        ['1.53', '2026-12-17', 'Cierre de mes: texto del mail y «No se actualiza»', [
            'Nuevo texto del mail de cierre: «Te enviamos tu resumen impositivo de cierre de (mes).», el link al portal y el saludo.',
            'Cierre de mes: en Cuentas Tributarias y Aviso ARBA, si falta actualizar, aparece «No se actualiza» para los clientes que no tienen ese archivo (p. ej. sin Cuentas Tributarias). Queda marcado en el cliente, deja de figurar como pendiente en los meses siguientes y se puede volver a controlar con «volver a controlar».',
        ]],
        ['1.52', '2026-12-17', 'Datos del cliente en el reporte resumido', [
            'Reporte mensual (pantalla, PDF y portal del cliente): debajo del nombre se muestran la condición frente al IVA, el domicilio fiscal, la actividad principal y los impuestos inscriptos, igual que en el reporte detallado.',
        ]],
        ['1.51', '2026-12-17', 'Período en «Lo que se liquidó este mes»', [
            'Reporte mensual: cada impuesto de «Lo que se liquidó este mes» muestra siempre el período debajo del nombre (antes se ocultaba cuando coincidía con el mes del reporte), así todas las filas quedan iguales.',
            'Convenio Multilateral figura como «Ingresos Brutos (Convenio Multilateral)».',
        ]],
        ['1.50', '2026-12-17', 'Pagos en el reporte detallado', [
            'Reporte detallado (PDF): nueva sección «Pagos · último año (ARCA y ARBA)» con los pagos consolidados (VEP pagados según la consulta de VEPs y lo imputado en la cuenta corriente de ARBA), su total, y los VEP y boletas emitidos sin pago registrado.',
        ]],
        ['1.49', '2026-12-17', 'Planes de pago finalizados en el reporte', [
            'Reporte mensual (Mi situación fiscal): si un plan de pago de ARCA terminó en el mes del reporte (se pagó o debitó la última cuota), aparece en «Planes de pago ARCA» como «Finalizado», con todas las cuotas pagas y saldo $ 0, y una línea que lo aclara. En los meses siguientes ya no se muestra.',
        ]],
        ['1.48', '2026-12-17', 'Eje por mes con el año', [
            'Evolución de facturación: cuando se agrupa por mes, todas las etiquetas del eje muestran mes y año («ene 26», «feb 26»…), en pantalla y en el PDF.',
        ]],
        ['1.47', '2026-12-17', 'Evolución de facturación: bruto, IVA y total en la tabla', [
            'Con «Total» seleccionado, la tabla de la evolución (pantalla y PDF) desglosa bruto (sin IVA), IVA y total: sólo ventas → Venta bruta, IVA, Total ventas y acumulado; sólo compras → Compra bruta, IVA, Total compras y acumulado; ventas y compras → las dos, más la diferencia.',
            'La pantalla y el PDF usan las mismas columnas.',
        ]],
        ['1.46', '2026-12-17', 'Reporte detallado: venta bruta, IVA y total ventas', [
            'En la tabla de Facturación del reporte detallado (responsables inscriptos): columnas Venta bruta, IVA débito y Total ventas, además de Neto compras, IVA crédito y Débito - crédito, con fila de totales.',
            'Venta bruta es la venta sin IVA (neto gravado, no gravado, exento y otros tributos), así venta bruta + IVA = total ventas.',
        ]],
        ['1.45', '2026-12-17', 'Un solo acceso a la evolución de facturación', [
            'En la ficha del cliente, los links «Evolución mensual» y «Evolución semanal» se unificaron en «Evolución de facturación». Adentro se elige Por mes, Por semana o Rango de fechas.',
        ]],
        ['1.44', '2026-12-17', 'Evolución de facturación: eje y barras de Total', [
            'En pantalla, las etiquetas del eje ya no se pisan: por semana se muestra la fecha de inicio (el rango completo queda en el globo y en la tabla) y, si hay muchas barras, una etiqueta cada tanto según el espacio.',
            'Con «Total» seleccionado, cada barra muestra el neto (sin IVA) en el color fuerte y el IVA arriba en un tono más claro, en pantalla y en el PDF. El globo detalla neto e IVA.',
        ]],
        ['1.43', '2026-12-17', 'Evolución de facturación: rango, ventas o compras y PDF', [
            'Nueva pestaña «Rango de fechas»: elegís desde y hasta (con atajos: este mes, mes anterior, últimos 3 meses, este año, año anterior) y cómo agrupar: automático, por día, por semana o por mes.',
            'Se puede ver ventas y compras juntas, sólo ventas o sólo compras, en las tres vistas. Con una sola serie se muestra el promedio por período y el acumulado.',
            'Botón «Exportar PDF»: genera el PDF de lo que estás viendo (indicadores, gráfico y tabla), con los mismos filtros.',
        ]],
        ['1.42', '2026-12-16', 'Responsable del cliente', [
            'Clientes: la columna Responsable es un desplegable con los usuarios del estudio; al elegir uno se guarda solo. Sólo lo cambian los administradores.',
            'La tabla de clientes ya no tiene scroll horizontal: Invitar y Link van debajo del email, y Actualizar ARCA y Desactivar debajo del estado.',
        ]],
        ['1.41', '2026-12-16', 'Anticipos del año siguiente', [
            'Anticipos de Ganancias y de Bienes Personales: el período es el año siguiente. El anticipo 3 que vence en diciembre de 2026 es «Anticipo 3° 2027».',
            'Se corrió un año el calendario y lo que ya estaba cargado de anticipos (presentaciones, importes, liquidador y VEP). Lo leído de archivos AG-nro-VEP-aaaa.pdf ya venía con el año correcto y no cambia.',
            'La consulta de VEPs de ARCA reconoce el anticipo («GANANT 3/2027» → Anticipo 3° 2027). Admite hasta el anticipo 10 (sociedades).',
        ]],
        ['1.40', '2026-12-16', 'Evolución de IVA en el reporte detallado', [
            'Reporte detallado (PDF): se suma el gráfico de evolución de IVA de los últimos 12 meses (débito y crédito fiscal, IVA pagado o a pagar en el año, saldo técnico y de libre disponibilidad), el mismo del resumen, para todos los clientes que presentan IVA. Si no hay DDJJ, la sección aparece con «Sin datos para mostrar».',
        ]],
        ['1.39', '2026-12-16', 'Convenio Multilateral en el reporte detallado', [
            'Reporte detallado (PDF): para los clientes con Convenio Multilateral, nueva sección con las DDJJ CM03 presentadas (determinado, valores que restan, a favor y a pagar) y el detalle por jurisdicción de la última, con coeficiente y alícuota.',
            'En los vencimientos del reporte, lo que se paga con VEP figura como «VEP emitido»; «Pagado» sólo cuando el pago está verificado.',
        ]],
        ['1.38', '2026-12-16', 'Anticipos de Ganancias por VEP', [
            'Anticipos de Ganancias: se leen los VEP con el nombre AG-nro-VEP-aaaa.pdf (n° de anticipo y año del anticipo, p. ej. AG-3-VEP-2027.pdf) dentro de la carpeta GPF o GPJ del cliente. La CUIT se toma de la carpeta.',
            'Los anticipos no llevan DDJJ: con el VEP emitido el anticipo queda liquidado y entra en la Tanda 3 con su importe.',
            'Si el anticipo no está en el calendario general (p. ej. los 10 anticipos de una sociedad), lo crea el mismo VEP, en el mes en que se generó.',
        ]],
        ['1.37', '2026-12-16', 'CM03 con formato viejo', [
            'Convenio Multilateral: ahora se leen también las CM03 con el formato anterior del aplicativo (código de jurisdicción al principio de la fila, como las de enero a abril de 2026).',
            'Las DDJJ CMM que ya se habían cargado antes de existir el lector de CM03 se vuelven a leer en la próxima sincronización, para que entren al cuadro.',
            'En la ficha, debajo del cuadro, se listan las DDJJ de la carpeta CM que no entraron y el motivo.',
            'La fecha de presentación se toma de la CM03 (antes podía quedar la fecha del archivo).',
        ]],
        ['1.36', '2026-12-16', 'Cuadro de DDJJ CM03', [
            'Convenio Multilateral: cuadro "DDJJ CM03 presentadas" por período (como el de IVA), con determinado, valores que restan y suman, a favor, a pagar, comprobantes y el detalle por jurisdicción.',
            'La liquidación estimada aparece sólo en los meses que todavía no tienen la CM03; por defecto, el mes siguiente a la última presentada.',
        ]],
        ['1.35', '2026-12-16', 'Lectura de la DDJJ CM03', [
            'La CM03 (CMM-CUIT-DDJJ-MMAA.pdf en la carpeta CM) se lee por jurisdicción: impuesto determinado, valores que restan y suman, saldo a favor y a pagar, con fecha y n.º de transacción.',
            'En la ficha, Convenio Multilateral muestra la DDJJ real del período; la estimación queda como detalle.',
            'El saldo a favor de cada jurisdicción se propone solo como saldo a favor anterior del mes siguiente.',
            'Si el cliente no tenía jurisdicciones cargadas, se arman con las de la CM03 (quedan para completar coeficientes y alícuotas).',
        ]],
        ['1.34', '2026-12-16', 'Carpetas de pagos, archivos de CM y 12 meses', [
            'Sincronizar lee las carpetas «Pagos ARCA» y «Pagos ARBA» (en la carpeta del cliente o dentro de la del año: cliente / 2026 / Pagos ARCA) con la consulta de VEPs, el aviso de deudas de ARBA y Cuentas Tributarias, sin importar el nombre del archivo.',
            'Convenio Multilateral en la carpeta CM: CMM-CUIT-DDJJ|VEP-MMAA.pdf (mensual, CM03) y CMA-CUIT-DDJJ|VEP-AAAA.pdf (anual, CM05).',
            'Impuestos y vencimientos en la ficha: últimos 6 meses por defecto, con opción de ver 12.',
        ]],
        ['1.33', '2026-12-16', 'Convenio Multilateral: retenciones y saldo a favor', [
            'Liquidación estimada por período: base imponible y, por jurisdicción, retenciones, percepciones, bancarias (SIRCREB) y saldo a favor anterior.',
            'Calcula el saldo a pagar o a favor de cada jurisdicción y lo guarda por mes; el saldo a favor que queda se propone solo en el mes siguiente.',
        ]],
        ['1.32', '2026-12-16', 'Convenio Multilateral en la ficha', [
            'Nueva sección "Convenio Multilateral" en la ficha de los clientes con IIBB CM o CM05.',
            'Se cargan régimen, jurisdicción sede, n.º de inscripción y, por jurisdicción, coeficiente unificado y alícuota, con control de que los coeficientes sumen 1.',
            'Cada configuración tiene "vigente desde": al cargar los coeficientes del año nuevo queda el historial.',
            'Cálculo estimado: base imponible (sugerida con las ventas netas del último mes) distribuida por jurisdicción con su impuesto.',
        ]],
        ['1.31', '2026-12-16', 'Honorarios: tilde de fee pagado', [
            'En la lista de Honorarios, el tilde "Fee pagado" registra el pago del honorario del mes con la fecha del tilde; destildándolo se quita.',
            'La lista muestra los extras del mes en su propia columna. Los pagos parciales, de otra fecha o medio, se cargan en la cuenta del cliente.',
        ]],
        ['1.30', '2026-12-16', 'Fee compartido', [
            'Honorarios: un cliente puede quedar incluido en el fee de otro (p. ej. el gerente dentro del fee de la sociedad). No genera honorarios propios y figura como "Incluido en otro fee".',
            'Si el cliente está vinculado a una sociedad o persona, se ofrece "o incluir en el fee de …" con un clic; también se maneja desde la cuenta del cliente.',
        ]],
        ['1.29', '2026-12-16', 'Honorarios y cuenta corriente (administradores)', [
            'Nueva sección "Honorarios" en el menú de arriba, sólo para administradores.',
            'Fee mensual por cliente con vigencia "desde" (al aumentarlo queda el historial); el honorario de cada mes se genera solo.',
            'Resumen del mes: a cobrar, cobrado, deuda total y estado de cada cliente (al día, debe el mes, atrasado), con botón "Cobrado" para registrar el pago rápido.',
            'Cuenta corriente de cada cliente: pagos (fecha y medio), cargos extra y bonificaciones, con saldo acumulado.',
        ]],
        ['1.28', '2026-12-16', 'Tanda 1.1: recibos de SAC', [
            'En junio y diciembre aparece la tanda 1.1 con los recibos SAC: archivos CUILSAC.pdf en Sueldos / año / mes de ese mismo mes.',
            'Plazo: 30/06 (1ª cuota) y 18/12 (2ª cuota), con aviso si no se enviaron.',
            'Mail: "Recibos SAC · diciembre 2026" con el texto para impresión, firma y archivo. También se puede mandar a varios clientes desde Envíos del mes.',
        ]],
        ['1.27', '2026-12-16', 'Recibos de haberes aparte en la tanda 1', [
            'En la tanda 1 los recibos de haberes van en su propio bloque, separados de monotributo y autónomos, con un enlace a cada recibo.',
            'Si el mail lleva recibos, dice "Compartimos los recibos de haberes del personal para su impresión, firma y archivo." y el asunto lo indica ("Recibos de haberes" o "DDJJ, VEP y recibos de haberes").',
        ]],
        ['1.26', '2026-12-16', 'VEP sin importe', [
            'Los VEP que quedaron guardados sin importe (leídos con una versión anterior) se vuelven a leer al sincronizar.',
            'Mientras tanto, la tanda avisa "VEP sin importe leído" en lugar de "Nada a pagar".',
        ]],
        ['1.25', '2026-12-16', 'Tandas numeradas y mails más simples', [
            'Las tandas se llaman Tanda 1, 2, 3 y 4, con una ayuda corta de qué suele ir en cada una.',
            'Los mails al cliente dicen "DDJJ y VEP" en el asunto y un texto genérico, sin la palabra tanda.',
        ]],
        ['1.24', '2026-12-16', 'Emails de clientes sin trabas', [
            'En Clientes, el email se puede cambiar libremente: vacío y ✓ le saca el email (deja de recibir mails y pierde su acceso propio).',
            'Se pueden poner varios emails separados por coma: el primero es el acceso al portal y todos reciben los mails.',
            'Un email que usó otro cliente antes se reasigna sin aviso de "ya existe".',
            'Si el email es el acceso vigente de otro cliente, se comparte: con ese email ve los dos clientes en su portal. Si es de un usuario del estudio, queda sólo para los mails.',
        ]],
        ['1.23', '2026-12-16', 'Corrección', [
            'Se corrigió la ficha del cliente que se cortaba y el error 500 de "Envíos del mes" después de la actualización 1.22 (faltaba crear una columna nueva en la base).',
        ]],
        ['1.22', '2026-12-15', 'Liquidación del mes por tandas', [
            'Ficha del cliente → "Liquidación del mes": paso a paso con 4 tandas. 1 Personales y sueldos (días 1 al 3), 2 Seguridad social y agentes (3 al 8), 3 IVA e IIBB (8 al 20) y 4 Cierre.',
            'Cada tanda muestra sus impuestos (liquidado, DDJJ, acuse, VEP e importe), el total a pagar y el botón "Enviar tanda", que abre el envío con todo tildado y el asunto armado.',
            'Nueva página "Envíos del mes" (botón en el Panel de control): todos los clientes por tanda, con alertas cuando se acerca el plazo y envío de una tanda a varios clientes a la vez.',
            'Se leen los recibos de haberes (CUIL.pdf en Sueldos / año / mes) y el VEP de monotributo mon-CUIT-MMAA.pdf; van en la tanda 1. Lo que va por débito automático no pide envío.',
            'El admin puede cambiar qué impuesto va en cada tanda.',
        ]],
        ['1.21', '2026-12-15', 'VEP de IIBB por pago electrónico', [
            'Se lee la constancia de "Pago Electrónico" de ARBA (Link / Pago Mis Cuentas): período, monto a pagar, vencimiento y código de pago.',
            'Los VEP guardan su vencimiento aparte de la fecha de emisión (ARBA y ARCA); "Enviar DDJJ y VEP" muestra el vencimiento real.',
            'Los VEP de IIBB que ya estaban en las carpetas se vuelven a leer en la próxima sincronización.',
        ]],
        ['1.20', '2026-12-15', 'Enviar DDJJ y VEP por mail', [
            'Nuevo botón "Enviar DDJJ y VEP" en la ficha del cliente (el de antes ahora dice "Enviar resumen por mail").',
            'Lista las DDJJ, acuses y VEP de su carpeta de Drive por período, con el importe a pagar y el vencimiento de cada VEP.',
            'A medida que tildás, suma el total a pagar de los VEP elegidos; si no hay VEP, indica "Nada a pagar".',
            'Manda los PDF adjuntos con el detalle y el total en el mail; queda registro de los últimos envíos.',
        ]],
        ['1.19', '2026-12-15', 'Facturación más compacta', [
            'Mis Comprobantes: columnas Neto ventas, IVA débito, Total ventas, Neto compras, IVA crédito, Total compras y Débito − crédito.',
            'Se sacaron las columnas de cantidad de comprobantes emitidos y recibidos para que la tabla entre sin scroll.',
        ]],
        ['1.18', '2026-12-15', 'Copiar CUIT', [
            'Ícono al lado de la CUIT para copiarla sin guiones (para pegarla en ARCA, ARBA y otros portales).',
            'Está en la ficha del cliente, en el listado de clientes, en Vista cliente y en el panel del portal.',
        ]],
        ['1.17', '2026-12-15', 'Pagos consolidados ARCA + ARBA', [
            'La sección Pagos del cliente junta los pagos de todos los organismos: ARCA (consulta de VEPs) y ARBA (estado de cuenta del aviso de deudas).',
            'En ARBA se descuentan las retenciones, percepciones y el saldo a favor de la DDJJ para mostrar sólo lo pagado; los períodos cubiertos sin pago y las boletas impagas quedan marcados.',
            'El aviso de deudas de ARBA se importa sin elegir el cliente: se reconoce por la CUIT.',
        ]],
        ['1.16', '2026-12-13', 'Secciones fijas en el resumen', [
            'Deudas con ARCA, deudas con ARBA, planes de pago ARCA y planes de pago ARBA salen siempre; si no hay datos, con la leyenda "Sin datos para mostrar".',
            'Se quitó el detalle debajo del total de "Lo que se liquidó este mes".',
        ]],
        ['1.15', '2026-12-13', 'Resumen de cierre del mes', [
            'El resumen pasa a ser la foto de cierre del mes: se llama por el mes de los vencimientos ("Cierre de diciembre 2026").',
            'Primera sección "Lo que se liquidó este mes": total liquidado, con VEP emitido o débito automático. El pago se confirma el mes siguiente, al cruzar las deudas.',
            'Nueva página "Cierre del mes" (botón en el Panel de control y en el menú): por cliente, si está todo liquidado, la fecha de Cuentas Tributarias y del aviso de ARBA, y su email.',
            'Envío del resumen de cierre a varios clientes a la vez; quedan marcados los listos que todavía no lo recibieron.',
        ]],
        ['1.14', '2026-12-13', 'Nuevo orden del resumen', [
            'Orden: este mes tenés que pagar, saldos a favor, actividad del mes y evolución de IVA, deudas con ARCA, deudas con ARBA, planes de pago ARCA.',
            'La evolución de IVA pasa a estar dentro de la sección de actividad del mes (pantalla y PDF).',
            '"Planes de facilidades" se llama ahora "Planes de pago ARCA".',
        ]],
        ['1.13', '2026-12-13', 'Evolución de IVA en "Mi situación fiscal"', [
            'Responsables inscriptos: gráfico de débito y crédito fiscal de los últimos 12 meses, con las DDJJ de Portal IVA.',
            'Debajo, el IVA pagado o a pagar en el año, el saldo técnico a favor de la última DDJJ y el saldo de libre disponibilidad.',
            'Se ve en pantalla y en el PDF del resumen (también el que va por mail).',
        ]],
        ['1.12', '2026-12-13', 'Estados contables (PUB) para SRL, SAS y SA', [
            'Nuevo régimen de ARCA "Estados contables (PUB)": vence 6 meses después de la fecha de balance.',
            'Fecha de balance (cierre de ejercicio) en el alta del cliente y en "Editar impuestos del cliente".',
            'Se marca solo para SRL, SAS y SA (por la razón social), también en las sociedades que ya estaban cargadas.',
            'Calendario del panel: aviso "⚑ Aviso EECC" 2 meses antes del vencimiento, con la lista de sociedades.',
        ]],
        ['1.11', '2026-12-12', 'La deuda incluye los planes de facilidades', [
            'Deuda con ARCA = Cuentas Tributarias + saldo pendiente de los planes (la deuda que pasa a un plan deja de figurar en el SCT).',
            'Resumen del cliente (web, PDF y mail): "Deudas con ARCA" suma una fila por cada plan con sus cuotas pendientes.',
            'Panel del cliente, recuadros del monotributista y ficha: la deuda indica cuánto corresponde a planes.',
        ]],
        ['1.10', '2026-12-12', 'Novedades y planes con pagos reales', [
            'Campanita de novedades: el control de versiones del tablero, con lo que se va sumando.',
            'Planes de facilidades: se cruza el cronograma con el detalle de pagos de Mis Facilidades (cuotas pagadas con fecha, impagas y pagos a cuenta).',
            'Varios planes por cliente: cada PDF se asigna por su número de plan, sin importar el nombre del archivo.',
            'Panel del cliente: "A pagar" suma las cuotas de planes y las tarjetas quedan alineadas.',
        ]],
        ['1.9', '2026-12-11', 'Planes de facilidades y situación fiscal del monotributista', [
            'Planes de facilidades de ARCA: se lee el cronograma de Mis Facilidades desde la subcarpeta PARCA o desde Importar archivos.',
            'Resumen del cliente: la cuota del plan en "Este mes tenés que pagar" y una sección Planes de facilidades.',
            'Mi situación fiscal (monotributistas): recuadros de deuda, tope de la categoría y facturación, y un gráfico de ventas y compras de 12 meses, también en el PDF.',
        ]],
        ['1.8', '2026-12-11', 'Vista cliente y comprobantes', [
            'Vista cliente: el estudio ve el portal exactamente como lo ve cada cliente, sin poder modificar nada.',
            'Vista detallada: links a la DDJJ, el acuse y el VEP en las tablas de IVA e IIBB ARBA (el cliente los abre sin acceso a Drive).',
            'El código del tablero quedó versionado en GitHub (tablero.tmestudio.wiz.com.ar).',
        ]],
        ['1.7', '2026-12-11', 'Panel de control', [
            'Tablero y calendario unificados en el Panel de control: recuadros, calendario del mes y detalle.',
            'Casilla de presentado con la fecha y columna "Liquidado por" para asignar a quién del estudio le toca cada impuesto.',
            'Menú simplificado: Importar archivos y Calendario de vencimientos pasaron al menú del usuario.',
        ]],
        ['1.6', '2026-12-11', 'Mails, pagos e IIBB ARBA', [
            'Mails con el diseño del estudio y envío por SMTP desde una casilla propia; aviso por mail al dar de alta usuarios y clientes.',
            'Pagos: se importa la consulta de VEPs de ARCA (aunque la baje el administrador) y se cruza con los VEP emitidos.',
            'Aviso de deudas de ARBA: verifica qué meses de IIBB quedaron pagos.',
            'IIBB ARBA: lectura de DDJJ, VEP y acuses, con la tabla de DDJJ presentadas en la ficha y en el reporte.',
            'F.931 pasa a llamarse EMPLEADOR-APORTES SEG. SOCIAL y se lee desde la carpeta Sueldos.',
        ]],
        ['1.5', '2026-12-10', 'Comprobantes de liquidación desde Drive', [
            'Carpeta de comprobantes por cliente: DDJJ, VEP y acuses se leen solos al sincronizar y marcan la presentación.',
            'Cuentas tributarias: comparación entre exportaciones de SCT y soporte del formato .xls.',
            'Resumen del cliente armado con los datos del tablero (sin la planilla), en la web, en PDF y por mail.',
        ]],
    ];

    public static function actual(): string
    {
        return self::LISTA[0][0];
    }

    private static function asegurarColumna(): void
    {
        if (!Db::one("SHOW COLUMNS FROM usuarios LIKE 'novedades_vistas'")) {
            Db::exec("ALTER TABLE usuarios ADD COLUMN novedades_vistas VARCHAR(20) NULL");
        }
    }

    /** ¿El usuario tiene versiones sin ver? */
    public static function hayNuevas(int $usuarioId): bool
    {
        self::asegurarColumna();
        $vista = (string)(Db::one('SELECT novedades_vistas FROM usuarios WHERE id=?', [$usuarioId])['novedades_vistas'] ?? '');
        return $vista === '' || version_compare(self::actual(), $vista, '>');
    }

    /** Versión que el usuario ya vio (null = ninguna): para resaltar lo nuevo. */
    public static function vista(int $usuarioId): ?string
    {
        self::asegurarColumna();
        return Db::one('SELECT novedades_vistas FROM usuarios WHERE id=?', [$usuarioId])['novedades_vistas'] ?? null;
    }

    public static function marcarVistas(int $usuarioId): void
    {
        self::asegurarColumna();
        Db::exec('UPDATE usuarios SET novedades_vistas=? WHERE id=?', [self::actual(), $usuarioId]);
    }
}
