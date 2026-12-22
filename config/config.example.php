<?php
/**
 * Configuración de ejemplo. NO lleva claves: el repositorio es público.
 *
 * En el servidor se copia como `config.local.php` en la RAÍZ del despliegue
 * (un nivel arriba de public/, fuera de la web) y se llenan los datos reales.
 * `config.local.php` está en .gitignore.
 */
return [
    // Identidad visual (la misma del Portal Tributario).
    'municipio' => [
        'ciudad'       => 'Paipa',
        'departamento' => 'Boyacá',
        'secretaria'   => 'Secretaría de Hacienda',
        'dependencia'  => 'Dirección de Impuestos, Rentas y Jurisdicción Coactiva',
        'telefono'     => '318 530 9285',
        'correo'       => 'impuestos@paipa-boyaca.gov.co',
        'direccion'    => 'Carrera 22 # 25-14, primer piso',
        'color'        => '#1fa49d',
        'colorOscuro'  => '#17756f',
        'portal'       => 'https://sistema.erpsoftsas.com/predial/dist/dashboard.php',
        'horario'      => '', // p. ej. 'Lunes a viernes, ...' (pedirlo a la Alcaldía)
        'enlaces'      => [
            'Estatuto de Rentas (Acuerdo 019 de 2022)' => 'https://www.paipa-boyaca.gov.co/Transparencia/Normatividad/Acuerdo%20019%20de%202022.pdf',
            'Régimen sancionatorio (Acuerdo 018 de 2024)' => 'https://www.paipa-boyaca.gov.co/Transparencia/Normatividad/Acuerdo%20018%20de%202024.pdf',
        ],
    ],

    // Base de datos del PREDIAL del municipio (la misma del sistema Laravel).
    'db' => [
        'servidor' => 'localhost',
        'base'     => 'erpsofts_paipa',
        'usuario'  => '',
        'clave'    => '',
    ],

    // Puntos de pago que se imprimen en la factura (los mismos de la
    // liquidación oficial de Paipa, facturaPDF_pai).
    'puntos_pago' => [
        'AGRARIO'      => '1511-007245-4',
        'BANCOLOMBIA'  => '038-851044-27',
        'BBVA'         => '001380660100000027',
        'BOGOTÁ'       => '676001340',
        'CONFIAR COOP' => '450006242',
        'DAVIVIENDA'   => '41600000803-5',
        'POPULAR'      => '261-72007-2',
    ],

    // usuarios.id (tabla del sistema de predial) con que se registra el
    // recálculo que hace SP_CALCULO_PREDIAL desde el portal.
    'usuario_sistema' => 1,

    // Pago en línea con AvalPay (PlacetoPay), el mismo comercio de ICA. Las
    // credenciales van SOLO en config.local.php del servidor. Sin url, login y
    // secret el botón "Pagar en línea" no aparece. En AvalPay se registra como
    // URL de notificación https://<dominio>/avalpay-aviso.php, y en Plesk una
    // tarea cada 15 minutos: herramientas/verificar-pagos.php.
    // 'avalpay' => [
    //     'url'             => 'https://checkout.avalpaycenter.com/api',
    //     'login'           => '',
    //     'secret'          => '',
    //     'activo'          => true,
    //     'usuarios_prueba' => [],   // documentos; vacío = todos ven el botón
    //     'proveedor'       => 5,    // generacion_pagos.proveedor de este portal
    //     'id_banco'        => 0,    // bancos.id del PSE; 0 = el de asobancaria 999
    //     'politica_datos'  => '',   // URL de la política de tratamiento de datos
    // ],

    // MISMA CUENTA QUE ICA (lo pidió el cliente): ruta del config.municipio.php
    // del módulo de ICA en el servidor. Las credenciales se leen de ahí (de la
    // tabla conf_parametros de ICA o de sus constantes PLACETOPAY_*), sin
    // copiarlas. Lo que se ponga en 'avalpay' arriba tiene prioridad; 'activo'
    // y 'usuarios_prueba' siguen saliendo de 'avalpay'. Con la cuenta de ICA los
    // avisos de AvalPay van a la URL de ICA: aquí el pago se confirma al volver
    // del banco y con la tarea herramientas/verificar-pagos.php.
    // 'avalpay_ica' => '',

    // Segundo botón: Bancolombia con 1cero1pay (2026-10-21), la misma API que
    // usaba el PSE anterior y con SUS MISMAS credenciales (2026-10-26): con
    // 'desde_bd' (por defecto) usuario, clave y entidad salen de
    // conf_medios_pagos de la base de predial, y fuente de pago, impuesto y
    // tipo de implementación del último intento del sistema viejo en
    // generacion_pagos. Lo que se escriba aquí manda sobre la base. Si falta
    // algo, el botón se ve deshabilitado ("Próximamente"); "verificar.php pago"
    // dice qué encontró. No hay aviso: el pago se confirma al ver su estado y
    // con herramientas/verificar-pagos.php.
    // 'unocerouno' => [
    //     'url'                 => 'https://www.1cero1pay.com/ApiPayment/api',
    //     'desde_bd'            => true,  // leer lo que falte de la base del sistema viejo
    //     'id_medio'            => 1,     // fila de conf_medios_pagos
    //     'usuario'             => '',    // vacío = el de la base
    //     'clave'               => '',
    //     'codigo_entidad'      => '',
    //     'id_impuesto'         => '',
    //     'fuente_pago'         => '',
    //     'tipo_implementacion' => '',
    //     'tipos_documento'     => [],   // id_tipo_identificacion => código; vacío = el de usuarios_pse
    //     'activo'              => true,
    //     'pruebas'             => false, // true con credenciales de pruebas: no registra pagos
    //     'usuarios_prueba'     => [],   // documentos; vacío = todos ven el botón
    //     'proveedor'           => 6,    // generacion_pagos.proveedor (distinto del PSE viejo, que era 1)
    //     'id_banco'            => 0,    // bancos.id para registrar el pago; 0 = asobancaria 999
    // ],

    // Tercer botón: Wompi (2026-11-21), Web Checkout por redirección. Sin 'wompi' ni
    // 'wompi_pse_anterior' no existe: ni botón, ni proveedor, ni consultas. Las tres llaves
    // deben ser del mismo ambiente (pub_prod_/prv_prod_/prod_integrity_ o las de test); con
    // llaves de pruebas solo pagan los 'usuarios_prueba' y un aprobado no registra pago. La
    // confirmación es la búsqueda por referencia con la llave privada (al volver de Wompi y
    // con herramientas/verificar-pagos.php cada 15 minutos); no usa URL de eventos.
    // "verificar.php pago" dice ambiente, de dónde salieron las llaves y si Wompi las acepta.
    // 'wompi' => [
    //     'public_key'      => '',     // pub_prod_...   (vacía = la del portal anterior)
    //     'private_key'     => '',     // prv_prod_...
    //     'integrity_key'   => '',     // prod_integrity_...
    //     'activo'          => true,
    //     'usuarios_prueba' => [],     // documentos; vacío = todos ven el botón
    //     'proveedor'       => 7,      // generacion_pagos.proveedor (que no lo use otro sistema)
    //     'id_banco'        => 0,      // bancos.id para registrar el pago; 0 = asobancaria 999
    //     'rotulo'          => 'Wompi · Tarjeta, Nequi y más',   // texto del botón
    // ],
    // Lo que falte en 'wompi' se lee del portal anterior del municipio (Angular), sin copiar
    // llaves: ruta de su assets/config.json (plataforma "WOMPI", solo si estaba activa).
    // 'wompi_pse_anterior' => '',

    // Factura (liquidación oficial, hoja de la Alcaldía): quién firma. La firma misma (JPEG, fuera
    // de public/ y del repositorio) es la de 'paz_salvo.firma'; sin ella queda el espacio en blanco.
    'factura' => [
        'firmante' => 'William Niño Echeverría',
        'cargo'    => 'Secretario de Hacienda Municipal',
    ],

    // Paz y salvo (formato del sistema oficial de Paipa, pazPDF_pai).
    'paz_salvo' => [
        'dependencia'    => 'Tesorería Municipal',
        'cargo'          => 'SECRETARIO(A) DE HACIENDA MUNICIPAL',
        'firma'          => '',   // ruta de la firma (JPEG, fuera de public/ y del repositorio)
        'elaboro'        => 'Portal de pago en línea',
        'correo'         => 'tesoreria@paipa-boyaca.gov.co',
        'direccion'      => 'Carrera 22 # 25 - 14',
        'valor'          => 0,    // costo del certificado; 0 = no se imprime
        'nota'           => 'Actualmente el municipio de Paipa no tiene adoptada la contribución de valorización para predios ubicados dentro de su jurisdicción.',
        'url_validacion' => '',   // vacío = validar.php de este portal (+ token)
    ],

    // Descargar "Mis predios" en Excel, con matrícula. 'valor' => false quita la columna del valor
    // de hoy (es el cálculo oficial: cerca de medio segundo por predio). Sin la clave no hay botón.
    // 'excel_predios' => ['activo' => true, 'valor' => true],

    // Determinación y Mandamiento de pago (dentro de cada predio): documentos de Gestión Predial, que trabaja sobre
    // la misma base. 'carpeta' es la de ese sistema en este servidor: de ahí se usa su clase de
    // enlaces firmados (no se copia ninguna clave) y se mira si el archivo existe. Sin esto
    // la pestaña no sale. "verificar.php modulos" dice si todo está en su sitio.
    // 'gestion_predial' => [
    //     'activo'  => true,
    //     'carpeta' => dirname(__DIR__) . '/<sitio de Gestión Predial>/gestionMorosos',
    //     'url'     => 'https://<sitio de Gestión Predial>/gestionMorosos/business/documentoPublico.php',
    // ],

    // Buzón del ciudadano (necesita 'gestion_predial' y la tabla de herramientas/instalar-buzon.php).
    // Solo cuentan las publicaciones desde 'desde'; sin esa fecha no hay buzón. El aviso por correo lo
    // manda la tarea herramientas/avisar-buzon.php (cada 15 minutos) y necesita 'url_publica'.
    // 'correo': 'no' | 'prueba' (solo los documentos de 'correo_prueba') | 'todos'. 'correo_ica': ruta del
    // microservicios/firmas/config.php de Industria y Comercio, para mandar desde su cuenta sin copiar la
    // clave; vacío = el correo del portal. Esa cuenta también manda los códigos de firma y Gmail le pone un
    // tope diario (unos 500): por eso 'correos_por_dia' va bajo.
    // 'buzon' => [
    //     'desde'               => '',      // AAAA-MM-DD
    //     'correo'              => 'no',
    //     'correo_prueba'       => [],
    //     'correo_ica'          => '',
    //     'correos_por_corrida' => 30,
    //     'correos_por_dia'     => 100,
    // ],

    // Zona horaria de las fechas que ve el contribuyente.
    'zona_horaria' => 'America/Bogota',

    // true solo en el equipo de desarrollo: muestra los errores en pantalla.
    'depurar' => false,
];
