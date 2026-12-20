<?php
declare(strict_types=1);

namespace TM;

use RuntimeException;

/**
 * WS de ARCA "Consulta de Padrón Constancia de Inscripción" (ws_sr_constancia_inscripcion), método getPersona_v2.
 * Usa el mismo certificado del estudio. En WSASS / Administrador de Relaciones hay que autorizar
 * el servicio ws_sr_constancia_inscripcion para ese certificado.
 */
final class Padron
{
    private const SERVICIO = 'ws_sr_constancia_inscripcion';
    private const URLS = [
        'homologacion' => 'https://awshomo.afip.gov.ar/sr-padron/webservices/personaServiceA5',
        'produccion'   => 'https://aws.afip.gov.ar/sr-padron/webservices/personaServiceA5',
    ];

    /** Valida el dígito verificador de una CUIT/CUIL. */
    public static function cuitValida(string $cuit): bool
    {
        $cuit = preg_replace('/\D/', '', $cuit);
        if (strlen($cuit) !== 11) return false;
        $mult = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $suma = 0;
        for ($i = 0; $i < 10; $i++) $suma += (int)$cuit[$i] * $mult[$i];
        $dv = 11 - ($suma % 11);
        $dv = $dv === 11 ? 0 : ($dv === 10 ? 9 : $dv);
        return $dv === (int)$cuit[10];
    }

    /**
     * Consulta los datos fiscales de una CUIT.
     * @return array{cuit:string, razon_social:string, tipo_persona:?string, estado:?string, condicion_iva:string,
     *               domicilio:?string, actividad:?string, impuestos:string[], errores:string[]}
     */
    public static function consultar(string $cuit): array
    {
        $cuit = preg_replace('/\D/', '', $cuit);
        if (!self::cuitValida($cuit)) throw new RuntimeException('La CUIT no es válida (dígito verificador incorrecto).');

        $t = Wsaa::ticket(self::SERVICIO);
        $env = '<?xml version="1.0" encoding="UTF-8"?>'
             . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:a5="http://a5.soap.ws.server.puc.sr/">'
             . '<soapenv:Header/><soapenv:Body><a5:getPersona_v2>'
             . '<token>' . Soap::esc($t['token']) . '</token>'
             . '<sign>' . Soap::esc($t['sign']) . '</sign>'
             . '<cuitRepresentada>' . Soap::esc((string)config('cuit_estudio')) . '</cuitRepresentada>'
             . '<idPersona>' . $cuit . '</idPersona>'
             . '</a5:getPersona_v2></soapenv:Body></soapenv:Envelope>';

        $xp = Soap::call(self::URLS[config('ambiente')], $env, false, '');

        $gen = $xp->query('//*[local-name()="datosGenerales"]')->item(0);
        $errores = [];
        foreach ($xp->query('//*[local-name()="errorConstancia"]/*[local-name()="error"]') as $e) $errores[] = trim($e->textContent);
        if (!$gen) {
            throw new RuntimeException($errores ? implode(' / ', $errores) : 'ARCA no devolvió datos para esa CUIT.');
        }

        $razon = Soap::val($xp, 'razonSocial', $gen);
        if (!$razon) $razon = trim((Soap::val($xp, 'apellido', $gen) ?? '') . ', ' . (Soap::val($xp, 'nombre', $gen) ?? ''), ', ');

        $domNode = $xp->query('.//*[local-name()="domicilioFiscal"]', $gen)->item(0);
        $domicilio = null;
        if ($domNode) {
            $domicilio = implode(', ', array_filter([
                Soap::val($xp, 'direccion', $domNode),
                Soap::val($xp, 'localidad', $domNode),
                Soap::val($xp, 'descripcionProvincia', $domNode),
                ($cp = Soap::val($xp, 'codPostal', $domNode)) ? "CP $cp" : null,
            ]));
        }

        // Impuestos inscriptos (régimen general y monotributo)
        $impuestos = [];
        foreach ($xp->query('//*[local-name()="impuesto"]/*[local-name()="descripcionImpuesto"]') as $n) {
            $impuestos[] = trim($n->textContent);
        }
        $impuestos = array_values(array_unique(array_filter($impuestos)));

        // Condición frente al IVA, deducida de los impuestos y del régimen
        $mono = $xp->query('//*[local-name()="datosMonotributo"]')->item(0);
        $catMono = $mono ? Soap::val($xp, 'descripcionCategoria', $mono) : null;
        $impUp = array_map('mb_strtoupper', $impuestos);
        if ($mono) {
            $condIva = 'Monotributo' . ($catMono ? " ($catMono)" : '');
        } elseif (array_filter($impUp, fn($i) => str_contains($i, 'IVA EXENTO'))) {
            $condIva = 'IVA Exento';
        } elseif (array_filter($impUp, fn($i) => $i === 'IVA' || str_starts_with($i, 'IVA '))) {
            $condIva = 'IVA Responsable Inscripto';
        } else {
            $condIva = 'No inscripto en IVA / consumidor final';
        }

        // Inicio de actividades sugerido: el período de alta más antiguo de los impuestos (AAAAMM → primer día del mes)
        $inicio = null;
        foreach ($xp->query('//*[local-name()="impuesto"]/*[local-name()="periodo"] | //*[local-name()="actividad"]/*[local-name()="periodo"]') as $n) {
            $pp = preg_replace('/\D/', '', $n->textContent);
            if (strlen($pp) === 6 && (int)substr($pp, 4, 2) >= 1 && (int)substr($pp, 4, 2) <= 12) {
                $f = substr($pp, 0, 4) . '-' . substr($pp, 4, 2) . '-01';
                if ($inicio === null || $f < $inicio) $inicio = $f;
            }
        }

        // Actividad principal (orden 1), si viene
        $actividad = null;
        foreach ($xp->query('//*[local-name()="actividad"]') as $a) {
            if ((Soap::val($xp, 'orden', $a) ?? '') === '1' || $actividad === null) {
                $actividad = trim((Soap::val($xp, 'idActividad', $a) ?? '') . ' - ' . (Soap::val($xp, 'descripcionActividad', $a) ?? ''), ' -');
                if ((Soap::val($xp, 'orden', $a) ?? '') === '1') break;
            }
        }

        return [
            'cuit'          => $cuit,
            'razon_social'  => $razon,
            'tipo_persona'  => Soap::val($xp, 'tipoPersona', $gen),
            'estado'        => Soap::val($xp, 'estadoClave', $gen),
            'condicion_iva' => $condIva,
            'domicilio'     => $domicilio,
            'actividad'     => $actividad ?: null,
            'inicio'        => $inicio,
            'impuestos'     => $impuestos,
            'errores'       => $errores,
        ];
    }

    /** Agrega a la tabla clientes las columnas de padrón si todavía no existen (migración automática). */
    public static function asegurarColumnas(): void
    {
        $cols = array_column(Db::all('SHOW COLUMNS FROM clientes'), 'Field');
        $nuevas = [
            'tipo_persona'       => 'VARCHAR(20) NULL',
            'estado_clave'       => 'VARCHAR(20) NULL',
            'condicion_iva'      => 'VARCHAR(80) NULL',
            'domicilio_fiscal'   => 'VARCHAR(300) NULL',
            'actividad'          => 'VARCHAR(300) NULL',
            'impuestos'          => 'TEXT NULL',
            'padron_actualizado' => 'DATETIME NULL',
            'email'              => 'VARCHAR(300) NULL',
            'inicio_actividades' => 'DATE NULL',
        ];
        foreach ($nuevas as $col => $def) {
            if (!in_array($col, $cols, true)) Db::exec("ALTER TABLE clientes ADD COLUMN `$col` $def");
        }
    }

    /** Guarda en el cliente los datos traídos de ARCA. */
    public static function guardar(int $clienteId, array $d): void
    {
        Db::exec('UPDATE clientes SET tipo_persona=?, estado_clave=?, condicion_iva=?, domicilio_fiscal=?, actividad=?,
                  impuestos=?, padron_actualizado=NOW(), inicio_actividades=COALESCE(inicio_actividades, ?) WHERE id=?',
            [$d['tipo_persona'], $d['estado'], $d['condicion_iva'], $d['domicilio'], $d['actividad'],
             json_encode($d['impuestos'], JSON_UNESCAPED_UNICODE), $d['inicio'] ?? null, $clienteId]);
    }
}
