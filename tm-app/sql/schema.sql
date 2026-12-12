-- TM Estudio - Dashboard impositivo
-- MySQL 8 / MariaDB 10.5+  (utf8mb4)

CREATE TABLE usuarios (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  email         VARCHAR(190) NOT NULL UNIQUE,
  nombre        VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,          -- password_hash() de PHP, nunca texto plano
  rol           ENUM('admin','operador','lectura') NOT NULL DEFAULT 'operador',
  activo        TINYINT(1) NOT NULL DEFAULT 1,
  ultimo_login  DATETIME NULL,
  creado        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE clientes (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  cuit          CHAR(11) NOT NULL UNIQUE,
  razon_social  VARCHAR(200) NOT NULL,
  responsable_id INT NULL,                      -- usuario del estudio a cargo
  activo        TINYINT(1) NOT NULL DEFAULT 1,
  notas         TEXT NULL,
  FOREIGN KEY (responsable_id) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Credenciales del ESTUDIO (no de cada cliente): los clientes delegan en la CUIT del estudio.
-- Todo lo sensible va cifrado con libsodium (ver src/Crypto.php). La clave maestra NO está en la base.
CREATE TABLE credenciales (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  tipo          ENUM('certificado_arca','clave_fiscal_arca','cit_arba') NOT NULL,
  ambiente      ENUM('homologacion','produccion') NOT NULL DEFAULT 'homologacion',
  cuit          CHAR(11) NOT NULL,              -- CUIT titular de la credencial (el estudio)
  usuario       VARCHAR(120) NULL,
  secreto_cif   BLOB NOT NULL,                  -- clave fiscal / CIT / clave privada PEM, cifrado
  certificado   TEXT NULL,                      -- certificado X.509 PEM (público, no hace falta cifrar)
  vence         DATE NULL,                      -- vencimiento del certificado, para alertar
  activo        TINYINT(1) NOT NULL DEFAULT 1,
  actualizado   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_cred (tipo, ambiente, cuit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cache de tickets del WSAA (valen ~12 h; ARCA rechaza pedir uno nuevo si el anterior sigue vigente)
CREATE TABLE wsaa_tickets (
  servicio      VARCHAR(60) NOT NULL,
  ambiente      ENUM('homologacion','produccion') NOT NULL,
  cuit          CHAR(11) NOT NULL,
  token         TEXT NOT NULL,
  sign          TEXT NOT NULL,
  expira        DATETIME NOT NULL,
  PRIMARY KEY (servicio, ambiente, cuit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Domicilio Fiscal Electrónico (WS Ventanilla Electrónica - veconsumerws)
CREATE TABLE dfe_comunicaciones (
  id_comunicacion BIGINT NOT NULL PRIMARY KEY,
  cliente_id      INT NOT NULL,
  fecha_publicacion DATETIME NULL,
  fecha_vencimiento DATETIME NULL,
  sistema_publicador VARCHAR(200) NULL,
  estado          VARCHAR(10) NULL,
  estado_desc     VARCHAR(100) NULL,
  asunto          VARCHAR(500) NULL,
  prioridad       TINYINT NULL,
  tiene_adjunto   TINYINT(1) NOT NULL DEFAULT 0,
  mensaje         MEDIUMTEXT NULL,              -- se completa solo al "consumir" (acción manual)
  revisada_por    INT NULL,                     -- control interno del estudio
  revisada_en     DATETIME NULL,
  detectada_en    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (cliente_id) REFERENCES clientes(id),
  FOREIGN KEY (revisada_por) REFERENCES usuarios(id),
  KEY ix_cliente_fecha (cliente_id, fecha_publicacion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Fotos diarias de Cuentas Tributarias (lo carga el robot de portal, fase 2)
CREATE TABLE sct_snapshots (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  cliente_id    INT NOT NULL,
  fecha         DATE NOT NULL,
  impuesto      VARCHAR(120) NOT NULL,
  periodo       VARCHAR(10) NULL,
  concepto      VARCHAR(200) NULL,
  deuda         DECIMAL(16,2) NOT NULL DEFAULT 0,
  saldo_favor   DECIMAL(16,2) NOT NULL DEFAULT 0,
  vencido       TINYINT(1) NOT NULL DEFAULT 0,
  FOREIGN KEY (cliente_id) REFERENCES clientes(id),
  KEY ix_cliente_fecha (cliente_id, fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Estado de Portal IVA por período (fase 2, solo lectura)
CREATE TABLE portal_iva_periodos (
  cliente_id    INT NOT NULL,
  periodo       CHAR(6) NOT NULL,               -- AAAAMM
  estado        VARCHAR(60) NULL,               -- p.ej. 'sin iniciar','en borrador','presentada'
  debito        DECIMAL(16,2) NULL,
  credito       DECIMAL(16,2) NULL,
  saldo         DECIMAL(16,2) NULL,
  cant_emitidos INT NULL,
  cant_recibidos INT NULL,
  actualizado   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (cliente_id, periodo),
  FOREIGN KEY (cliente_id) REFERENCES clientes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Registro de corridas y errores de los procesos automáticos
CREATE TABLE sync_log (
  id            BIGINT AUTO_INCREMENT PRIMARY KEY,
  proceso       VARCHAR(40) NOT NULL,           -- 'dfe','sct','portal_iva'
  cliente_id    INT NULL,
  ok            TINYINT(1) NOT NULL,
  detalle       TEXT NULL,
  creado        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_proceso (proceso, creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
