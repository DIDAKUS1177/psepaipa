<?php
/**
 * Crea la tabla del buzón (pse_buzon) en la base de predial. Es la única tabla
 * que agrega el portal; no toca ninguna otra. Solo por línea de comandos.
 *
 *   php herramientas/instalar-buzon.php             dice si está (no escribe)
 *   php herramientas/instalar-buzon.php --aplicar   la crea si falta
 */

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/arranque.php';

echo 'Base ' . Db::valor('SELECT DB_NAME()') . "\n";
if (Buzon::instalado()) {
    echo 'La tabla pse_buzon ya existe, con ' . Db::valor('SELECT COUNT(*) FROM pse_buzon') . " filas. Nada que hacer.\n";
    exit(0);
}
if (!in_array('--aplicar', $argv, true)) {
    echo "La tabla pse_buzon NO existe. Con --aplicar se crea.\n";
    exit(0);
}
Db::pdo()->exec("CREATE TABLE pse_buzon (
    id              int IDENTITY(1,1) NOT NULL CONSTRAINT PK_pse_buzon PRIMARY KEY,
    documento       nvarchar(30) NOT NULL,
    id_predio_pago  int NOT NULL,
    tipo            char(1) NOT NULL,
    publicado       date NOT NULL,
    leido_en        datetime NULL,
    correo_en       datetime NULL,
    correo_estado   varchar(12) NULL,
    correo_intentos int NOT NULL CONSTRAINT DF_pse_buzon_intentos DEFAULT 0,
    created_at      datetime NOT NULL CONSTRAINT DF_pse_buzon_creado DEFAULT GETDATE(),
    CONSTRAINT UQ_pse_buzon UNIQUE (documento, id_predio_pago, tipo, publicado)
)");
echo Buzon::instalado() ? "Tabla pse_buzon creada.\n" : "FALLA: la tabla no quedó creada.\n";
exit(Buzon::instalado() ? 0 : 1);
