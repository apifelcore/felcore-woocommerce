<?php
/** PDF propios de un documento emitido: ticket de 80 mm y tamaño carta. Los datos salen del XML certificado. */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el mensaje se escapa donde se imprime.

require_once dirname(__DIR__) . '/lib/fpdf/fpdf.php';
require_once dirname(__DIR__) . '/lib/qrcode.php';

/** Unidades en puntos, como los diseños originales. */
class Felcore_Pdf extends Felcore_FPDF
{
    public function __construct($tamano)
    {
        parent::__construct('P', 'pt', $tamano);
        $this->SetAutoPageBreak(false);
        $this->cMargin = 0;
    }

    /** Las fuentes estándar solo tienen caracteres de Windows-1252. */
    public static function limpio($texto)
    {
        $texto = mb_convert_encoding(preg_replace('/\s+/u', ' ', (string) $texto), 'Windows-1252', 'UTF-8');
        return trim($texto);
    }

    public function lineas($texto, $ancho, $tamano, $negrita = false)
    {
        $this->SetFont('Helvetica', $negrita ? 'B' : '', $tamano);
        $lineas = array();
        $actual = '';
        foreach (explode(' ', self::limpio($texto)) as $palabra) {
            $prueba = '' === $actual ? $palabra : $actual . ' ' . $palabra;
            if ($this->GetStringWidth($prueba) <= $ancho) {
                $actual = $prueba;
                continue;
            }
            if ('' !== $actual) {
                $lineas[] = $actual;
            }
            // Una palabra más ancha que la columna se parte.
            while (strlen($palabra) > 1 && $this->GetStringWidth($palabra) > $ancho) {
                $n = strlen($palabra) - 1;
                while ($n > 1 && $this->GetStringWidth(substr($palabra, 0, $n)) > $ancho) {
                    $n--;
                }
                $lineas[] = substr($palabra, 0, $n);
                $palabra = substr($palabra, $n);
            }
            $actual = $palabra;
        }
        if ('' !== $actual) {
            $lineas[] = $actual;
        }
        return $lineas;
    }

    public function alto($texto, $ancho, $tamano, $negrita = false)
    {
        return count($this->lineas($texto, $ancho, $tamano, $negrita)) * $tamano * 1.2;
    }

    /** Escribe y devuelve la posición vertical donde termina. */
    public function texto($texto, $x, $y, $ancho, $tamano, $color = '#000000', $negrita = false, $lado = 'L')
    {
        $lineas = $this->lineas($texto, $ancho, $tamano, $negrita);
        list($r, $g, $b) = sscanf($color, '#%02x%02x%02x');
        $this->SetTextColor($r, $g, $b);
        foreach ($lineas as $linea) {
            $this->SetXY($x, $y);
            $this->Cell($ancho, $tamano * 1.2, $linea, 0, 0, $lado);
            $y += $tamano * 1.2;
        }
        return $y;
    }

    public function raya($x, $y, $ancho, $color = '#000000')
    {
        list($r, $g, $b) = sscanf($color, '#%02x%02x%02x');
        $this->SetDrawColor($r, $g, $b);
        $this->Line($x, $y, $x + $ancho, $y);
    }

    public function caja($x, $y, $ancho, $alto, $color, $estilo = 'D')
    {
        list($r, $g, $b) = sscanf($color, '#%02x%02x%02x');
        $this->SetDrawColor($r, $g, $b);
        $this->SetFillColor($r, $g, $b);
        $this->Rect($x, $y, $ancho, $alto, $estilo);
    }

    public function qr($texto, $x, $y, $lado)
    {
        $qr = \Felcore\Qr\QRCode::getMinimumQRCode($texto, \Felcore\Qr\QR_ERROR_CORRECT_LEVEL_M);
        $n = $qr->getModuleCount();
        $m = $lado / $n;
        $this->SetFillColor(0);
        for ($f = 0; $f < $n; $f++) {
            for ($c = 0; $c < $n; $c++) {
                // Los módulos seguidos van en un solo trazo: sin líneas blancas entre ellos.
                $inicio = $c;
                while ($c < $n && $qr->isDark($f, $c)) {
                    $c++;
                }
                if ($c > $inicio) {
                    $this->Rect($x + $inicio * $m, $y + $f * $m, ($c - $inicio) * $m, $m + 0.05, 'F');
                }
            }
        }
    }

    /** Logo dentro del espacio indicado; devuelve el alto usado. $centro: ancho en el que se centra. */
    public function logo($logo, $x, $y, $max_ancho, $max_alto, $centro = 0)
    {
        if (!$logo) {
            return 0;
        }
        $escala = min($max_ancho / $logo['ancho'], $max_alto / $logo['alto'], 1);
        $ancho = $logo['ancho'] * $escala;
        $this->Image($logo['archivo'], $centro ? $x + ($centro - $ancho) / 2 : $x, $y, $ancho, 0, 'PNG');
        return $logo['alto'] * $escala;
    }
}

class Felcore_Impresion
{
    const MM = 2.834645669;

    const AZUL = '#0a3d7a';

    const TINTA = '#444050';

    const GRIS = '#625e70';

    const LINEA = '#e5e3ea';

    /** Frases más comunes de la SAT (tipo-escenario). Las demás no se imprimen. */
    const FRASES = array(
        '1-1' => 'Sujeto a pagos trimestrales ISR',
        '1-2' => 'Sujeto a retención definitiva ISR',
        '1-3' => 'Sujeto a pago directo ISR',
        '2-1' => 'Agente de Retención del IVA',
        '3-1' => 'No genera derecho a crédito fiscal',
        '4-1' => 'Exenta del IVA (art. 7 núm. 2 Ley del IVA)',
    );

    const TIPOS = array(
        'FACT' => 'FACTURA', 'FPEQ' => 'FACTURA PEQUEÑO CONTRIBUYENTE',
        'FCAM' => 'FACTURA CAMBIARIA', 'FCAP' => 'FACTURA CAMBIARIA PEQUEÑO CONTRIBUYENTE',
        'NCRE' => 'NOTA DE CRÉDITO',
    );

    const NOTA_PAGO = 'Al vencimiento, pagar al emisor el saldo pendiente.';

    const ACEPTACION = 'Acepto la presente factura cambiaria y declaro haber recibido a mi entera satisfacción las mercaderías y/o servicios detallados en la misma, obligándome a pagar incondicionalmente a la orden del emisor el saldo adeudado, en el lugar, fechas y condiciones de pago estipulados en este documento, de conformidad con los artículos 591 al 604 del Código de Comercio de Guatemala, Decreto 2-70 del Congreso de la República y sus reformas.';

    /** $formato: ticket o carta. */
    public static function pdf($d, $formato)
    {
        $t = self::datos($d);
        try {
            return 'ticket' === $formato ? self::ticket($t) : self::carta($t);
        } finally {
            if ($t['logo']) {
                wp_delete_file($t['logo']['archivo']);
            }
        }
    }

    private static function datos($d)
    {
        $dom = new DOMDocument();
        if (!@$dom->loadXML(Felcore_Documentos::xml($d), LIBXML_NONET)) {
            throw new Felcore_Error(__('No se pudo leer el documento certificado.', 'felcore-fel'));
        }
        $xpath = new DOMXPath($dom);
        // Sin prefijo: cambia entre certificadores.
        $nodos = function ($ruta, $base = null) use ($xpath) {
            $pasos = array_map(function ($paso) {
                return '@' === $paso[0] ? $paso : "*[local-name()='$paso']";
            }, explode('/', $ruta));
            return $xpath->query('.//' . implode('/', $pasos), $base);
        };
        $v = function ($ruta, $base = null) use ($nodos) {
            $n = $nodos($ruta, $base);
            return $n->length ? trim($n->item(0)->textContent) : '';
        };
        $q = function ($monto) {
            return 'Q' . number_format((float) $monto, 2);
        };
        // Hora de Guatemala tal como viene: puede traer «Z» sin ser UTC, así que no se convierte.
        $fecha = function ($iso) {
            return preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})/', $iso, $p) ? "$p[3]/$p[2]/$p[1] $p[4]" : $iso;
        };

        $items = array();
        foreach ($nodos('Items/Item') as $item) {
            $cantidad = $v('Cantidad', $item);
            $items[] = array(
                'cantidad' => is_numeric($cantidad) ? (string) (float) $cantidad : $cantidad,
                'descripcion' => $v('Descripcion', $item),
                'total' => $q($v('Total', $item)),
            );
        }
        $impuestos = array();
        foreach ($nodos('TotalImpuestos/TotalImpuesto') as $impuesto) {
            $impuestos[] = array($impuesto->getAttribute('NombreCorto'), $q($impuesto->getAttribute('TotalMontoImpuesto')));
        }
        $frases = array();
        foreach ($nodos('Frases/Frase') as $frase) {
            $frases[] = self::FRASES[$frase->getAttribute('TipoFrase') . '-' . $frase->getAttribute('CodigoEscenario')] ?? '';
        }
        $tipo = $v('DatosGenerales/@Tipo');
        $credito = null;
        if (in_array($tipo, array('FCAM', 'FCAP'), true)) {
            $cuerpo = json_decode($d->cuerpo, true);
            $dia = function ($iso) {
                return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $p) ? "$p[3]/$p[2]/$p[1]" : $iso;
            };
            $inicial = (float) ($cuerpo['abono'] ?? 0);
            $credito = array('filas' => array_filter(array(
                'Número de pagos:' => (string) ($cuerpo['periodos'] ?? ''),
                'Pago inicial:' => $inicial > 0 ? $q($inicial) : '',
                'Saldo a crédito:' => $q((float) $v('Totales/GranTotal') - $inicial),
                'Vence:' => $dia((string) ($cuerpo['fecha_fin'] ?? '')),
            )), 'abonos' => array());
            foreach ($nodos('AbonosFacturaCambiaria/Abono') as $abono) {
                $credito['abonos'][] = array($v('NumeroAbono', $abono), $dia($v('FechaVencimiento', $abono)), $q($v('MontoAbono', $abono)));
            }
        }
        $pedido = wc_get_order($d->pedido_id);
        return array(
            'comercial' => $v('Emisor/@NombreComercial') ?: $v('Emisor/@NombreEmisor'),
            'emisor' => $v('Emisor/@NombreEmisor'),
            'nit_emisor' => $v('Emisor/@NITEmisor'),
            'direccion' => $v('DireccionEmisor/Direccion'),
            'establecimiento' => $v('Emisor/@CodigoEstablecimiento'),
            'titulo' => 'NCRE' === $tipo ? 'Nota de crédito' : 'Factura',
            'credito' => $credito,
            'tipo' => (self::TIPOS[$tipo] ?? $tipo) . ('SI' === $v('DatosGenerales/@Exp') ? ' DE EXPORTACIÓN' : '') . ' ELECTRÓNICA EN LÍNEA (FEL)',
            'aviso' => 'annulled' === $d->estado ? 'DOCUMENTO ANULADO' : ($d->sandbox ? 'PRUEBA: SIN VALIDEZ FISCAL' : ''),
            'serie' => $v('NumeroAutorizacion/@Serie') ?: $d->serie,
            'numero' => $v('NumeroAutorizacion/@Numero') ?: $d->numero,
            'autorizacion' => $v('Certificacion/NumeroAutorizacion') ?: $d->autorizacion,
            'emision' => $fecha($v('DatosGenerales/@FechaHoraEmision')),
            'certificacion' => $fecha($v('Certificacion/FechaHoraCertificacion')),
            'nit_receptor' => $v('Receptor/@IDReceptor'),
            'receptor' => $v('Receptor/@NombreReceptor'),
            'pedido' => $pedido ? $pedido->get_order_number() : (string) $d->pedido_id,
            'origen' => $v('ReferenciasNota/@NumeroAutorizacionDocumentoOrigen'),
            'items' => $items,
            'impuestos' => $impuestos,
            'total' => $q($v('Totales/GranTotal')),
            'frases' => array_values(array_filter($frases)),
            'certificador' => $v('Certificacion/NombreCertificador'),
            'nit_certificador' => $v('Certificacion/NITCertificador'),
            'mensaje' => __('¡Gracias por su compra!', 'felcore-fel'),
            'url' => home_url('/'),
            'logo' => self::logo(),
        );
    }

    /** Logo del tema como PNG sobre blanco: FPDF no admite WebP y una térmica no imprime transparencias. */
    private static function logo()
    {
        $archivo = get_attached_file((int) get_theme_mod('custom_logo'));
        if (!$archivo || !is_readable($archivo) || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $imagen = @imagecreatefromstring((string) file_get_contents($archivo));
        if (!$imagen) {
            return null; // SVG o archivo dañado.
        }
        $escala = min(1, 600 / imagesx($imagen), 600 / imagesy($imagen));
        $ancho = max(1, (int) round(imagesx($imagen) * $escala));
        $alto = max(1, (int) round(imagesy($imagen) * $escala));
        $lienzo = imagecreatetruecolor($ancho, $alto);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $imagen, 0, 0, 0, 0, $ancho, $alto, imagesx($imagen), imagesy($imagen));
        $temporal = tempnam(get_temp_dir(), 'felcore');
        return $temporal && imagepng($lienzo, $temporal) ? array('archivo' => $temporal, 'ancho' => $ancho, 'alto' => $alto) : null;
    }

    private static function ticket($t)
    {
        // La primera pasada mide; la segunda ajusta el papel al contenido.
        $alto = self::dibujar_ticket(new Felcore_Pdf(array(80 * self::MM, 14000)), $t);
        $pdf = new Felcore_Pdf(array(80 * self::MM, max(80 * self::MM + 1, ceil($alto))));
        self::dibujar_ticket($pdf, $t);
        return $pdf->Output('S');
    }

    private static function dibujar_ticket($pdf, $t)
    {
        $x = 4 * self::MM;
        $w = 72 * self::MM;
        $y = $x;
        $pdf->SetTitle($t['titulo'] . ' ' . $t['serie'] . '-' . $t['numero'], true);
        $pdf->AddPage();
        $pdf->SetLineWidth(0.5);
        $centro = function ($texto, $tamano = 8, $negrita = false) use ($pdf, $x, $w, &$y) {
            $y = $pdf->texto($texto, $x, $y, $w, $tamano, '#000000', $negrita, 'C');
        };
        $par = function ($izquierda, $derecha, $tamano = 8, $negrita = false) use ($pdf, $x, $w, &$y) {
            $pdf->texto($izquierda, $x, $y, $w * 0.45, $tamano, '#000000', $negrita);
            $y = max($y + $tamano * 1.2, $pdf->texto($derecha, $x + $w * 0.4, $y, $w * 0.6, $tamano, '#000000', $negrita, 'R'));
        };
        $raya = function () use ($pdf, $x, $w, &$y) {
            for ($i = 0; $i < $w; $i += 3) {
                $pdf->raya($x + $i, $y + 3, 1.5);
            }
            $y += 7;
        };
        $fila = function ($cantidad, $descripcion, $total, $negrita = false) use ($pdf, $x, $w, &$y) {
            $c = 9 * self::MM;
            $m = 18 * self::MM;
            $pdf->texto($total, $x + $w - $m, $y, $m, 8, '#000000', $negrita, 'R');
            $y = max(
                $pdf->texto($cantidad, $x, $y, $c - 2, 8, '#000000', $negrita),
                $pdf->texto($descripcion, $x + $c, $y, $w - $c - $m - 2, 8, '#000000', $negrita)
            ) + 1.5;
        };

        $logo = $pdf->logo($t['logo'], $x, $y, 48 * self::MM, 25 * self::MM, $w);
        $y += $logo ? $logo + 4 : 0;
        $centro($t['comercial'], 11, true);
        if ($t['emisor'] !== $t['comercial']) {
            $centro($t['emisor']);
        }
        $centro('NIT: ' . $t['nit_emisor']);
        $centro($t['direccion']);
        $centro('Establecimiento ' . $t['establecimiento']);
        $raya();
        $centro($t['tipo'], 8, true);
        if ($t['aviso']) {
            $centro('*** ' . $t['aviso'] . ' ***', 11, true);
        }
        $par('Serie:', $t['serie'], 8, true);
        $par('Número:', $t['numero'], 8, true);
        $y = $pdf->texto('Autorización:', $x, $y, $w, 8);
        $y = $pdf->texto($t['autorizacion'], $x, $y, $w, 7, '#000000', true);
        $par('Fecha emisión:', $t['emision']);
        $par('Fecha certificación:', $t['certificacion']);
        if ($t['origen']) {
            $y = $pdf->texto('Factura de origen:', $x, $y, $w, 8);
            $y = $pdf->texto($t['origen'], $x, $y, $w, 7);
        }
        $raya();
        $par('NIT receptor:', $t['nit_receptor'], 8, true);
        $y = $pdf->texto('Nombre: ' . $t['receptor'], $x, $y, $w, 8);
        $par('Pedido:', $t['pedido']);
        $raya();
        $fila('Cant', 'Descripción', 'Total', true);
        foreach ($t['items'] as $item) {
            $fila($item['cantidad'], $item['descripcion'], $item['total']);
        }
        $raya();
        foreach ($t['impuestos'] as $impuesto) {
            $par($impuesto[0] . ' incluido:', $impuesto[1]);
        }
        $par('TOTAL:', $t['total'], 11, true);
        $raya();
        if ($t['credito']) {
            $centro('CONDICIONES DE CRÉDITO', 8, true);
            foreach ($t['credito']['filas'] as $etiqueta => $valor) {
                $par($etiqueta, $valor);
            }
            if ($t['credito']['abonos']) {
                $y += 3;
                $centro('Calendario de pagos', 8, true);
                $fila('No.', 'Vence', 'Monto', true);
                foreach ($t['credito']['abonos'] as $abono) {
                    $fila($abono[0], $abono[1], $abono[2]);
                }
            }
            $centro(self::NOTA_PAGO, 7);
            $raya();
            $y = $pdf->texto(self::ACEPTACION, $x, $y, $w, 7) + 35;
            $pdf->raya($x + 6 * self::MM, $y, $w - 12 * self::MM);
            $y += 3;
            $centro('Firma del aceptante');
            foreach (array('Nombre:', 'DPI:', 'Fecha:') as $campo) {
                $y += 7;
                $pdf->texto($campo, $x, $y, 40, 8);
                $pdf->raya($x + 40, $y + 9, $w - 40);
                $y += 9.6;
            }
            $raya();
        }
        foreach ($t['frases'] as $frase) {
            $centro($frase);
        }
        $centro('Certificador: ' . $t['certificador'], 7);
        $centro('NIT certificador: ' . $t['nit_certificador'], 7);
        $raya();
        $centro($t['mensaje'], 9, true);
        $lado = 28 * self::MM;
        $pdf->qr($t['url'], $x + ($w - $lado) / 2, $y + 4, $lado);
        $y += $lado + 8;
        $centro($t['url'], 7);
        return $y + $x;
    }

    private static function carta($t)
    {
        $m = 40;
        $w = 612 - 2 * $m;
        $fin = 792 - $m;
        $pdf = new Felcore_Pdf(array(612, 792));
        $pdf->SetTitle($t['titulo'] . ' ' . $t['serie'] . '-' . $t['numero'], true);
        $pdf->AliasNbPages();
        $pdf->SetLineWidth(0.7);
        $y = $m;
        $inicio = function () use ($pdf, $t, $m, $w, &$y) {
            $pdf->AddPage();
            $y = $m;
            if ($t['aviso']) {
                $pdf->caja($m, $y, $w, 24, '#b42318', 'F');
                $pdf->texto($t['aviso'], $m, $y + 5, $w, 12, '#ffffff', true, 'C');
                $y += 36;
            }
        };
        $otra = function () use ($pdf, $t, $m, $w, &$y, $inicio) {
            $inicio();
            $pdf->texto($t['titulo'] . ' ' . $t['serie'] . '-' . $t['numero'], $m, $y, 430, 11, self::AZUL, true);
            $pdf->texto('Autorización: ' . $t['autorizacion'], $m, $y + 16, 430, 9, self::GRIS);
            $pdf->texto('Página ' . $pdf->PageNo() . ' de {nb}', 432, $y, 140, 9, self::GRIS, false, 'R');
            $y += 40;
        };
        $cabecera = function () use ($pdf, $m, $w, &$y) {
            $pdf->caja($m, $y, $w, 26, self::AZUL, 'F');
            $pdf->texto('Cant.', 50, $y + 7, 50, 10, '#ffffff', true);
            $pdf->texto('Descripción', 110, $y + 7, 335, 10, '#ffffff', true);
            $pdf->texto('Total', 455, $y + 7, 107, 10, '#ffffff', true, 'R');
            $y += 26;
        };

        $inicio();
        $arriba = $y;
        $logo = $pdf->logo($t['logo'], $m, $y, 160, 70);
        $y += $logo ? $logo + 10 : 0;
        $y = $pdf->texto($t['comercial'], $m, $y, 238, 16, self::AZUL, true) + 5;
        if ($t['emisor'] !== $t['comercial']) {
            $y = $pdf->texto($t['emisor'], $m, $y, 238, 10, self::TINTA) + 2;
        }
        $y = $pdf->texto('NIT: ' . $t['nit_emisor'], $m, $y, 238, 10, self::TINTA) + 2;
        $y = $pdf->texto($t['direccion'], $m, $y, 238, 9, self::GRIS) + 2;
        $y = $pdf->texto('Establecimiento ' . $t['establecimiento'], $m, $y, 238, 9, self::GRIS);

        $f = $pdf->texto($t['tipo'], 310, $arriba + 13, 248, 11, self::AZUL, true);
        $pdf->raya(310, $f + 7, 248, self::LINEA);
        $f += 16;
        $pdf->texto('Serie', 310, $f, 112, 9, self::GRIS);
        $f = $pdf->texto('Número', 432, $f, 126, 9, self::GRIS) + 2;
        $f = max($pdf->texto($t['serie'], 310, $f, 112, 11, self::TINTA, true), $pdf->texto($t['numero'], 432, $f, 126, 11, self::TINTA, true)) + 8;
        foreach (array_filter(array('Autorización' => $t['autorizacion'], 'Factura de origen' => $t['origen'])) as $etiqueta => $valor) {
            $f = $pdf->texto($etiqueta, 310, $f, 248, 9, self::GRIS) + 2;
            $f = $pdf->texto($valor, 310, $f, 248, 9, self::TINTA, true) + 9;
        }
        foreach (array('Fecha de emisión' => $t['emision'], 'Fecha de certificación' => $t['certificacion']) as $etiqueta => $valor) {
            $pdf->texto($etiqueta, 310, $f, 110, 9, self::GRIS);
            $f = $pdf->texto($valor, 420, $f, 138, 9, self::TINTA, false, 'R') + 4;
        }
        $pdf->caja(296, $arriba, 276, $f + 9 - $arriba, self::LINEA);
        $y = max($y, $f + 9) + 18;

        $pdf->raya($m, $y, $w, self::LINEA);
        $y += 12;
        $receptor = function ($etiqueta, $valor, $x, $ancho) use ($pdf, &$y) {
            $pdf->texto($etiqueta, $x, $y, $ancho, 9, self::GRIS);
            return $pdf->texto($valor, $x, $y + 14, $ancho, 11, self::AZUL, true);
        };
        $y = max($receptor('Receptor', $t['receptor'], $m, 280), $receptor('NIT receptor', $t['nit_receptor'], 332, 115), $receptor('Pedido', $t['pedido'], 460, 112)) + 14;

        // Totales, notas y pie: se dibujan juntos, así que se miden antes.
        $notas = array_merge($t['frases'], array('Certificador: ' . $t['certificador'] . ' · NIT ' . $t['nit_certificador']));
        $alto_notas = 20;
        foreach ($notas as $nota) {
            $alto_notas += $pdf->alto($nota, $w - 28, 9) + 3;
        }
        $alto_pie = 16 + 92 + 2 * $pdf->alto($t['url'], $w, 9);
        $condiciones = $t['credito'] ? $t['credito']['filas'] : array();
        $abonos = $t['credito'] ? $t['credito']['abonos'] : array();
        $alto_credito = $t['credito'] ? 35 + 15 * (max(count($condiciones), count($abonos)) + 1) : 0;
        $cierre = 16 + 16 * count($t['impuestos']) + 32 + 20 + ($alto_credito ? $alto_credito + 10 : 0) + $alto_notas + 24 + $alto_pie;

        $cabecera();
        $ultimo = count($t['items']) - 1;
        foreach ($t['items'] as $i => $item) {
            $alto = 9 + max($pdf->alto($item['descripcion'], 335, 10), $pdf->alto($item['cantidad'], 50, 10), 12);
            // La última fila acompaña a los totales.
            if ($y + $alto + ($i === $ultimo ? $cierre : 0) > $fin) {
                $otra();
                $cabecera();
            }
            $pdf->texto($item['cantidad'], 50, $y + 4.5, 50, 10, self::TINTA);
            $pdf->texto($item['descripcion'], 110, $y + 4.5, 335, 10, self::TINTA);
            $pdf->texto($item['total'], 455, $y + 4.5, 107, 10, self::TINTA, false, 'R');
            $y += $alto;
            $pdf->raya($m, $y, $w, self::LINEA);
        }
        $y += 16;
        foreach ($t['impuestos'] as $impuesto) {
            $pdf->texto($impuesto[0] . ' incluido', 338, $y, 107, 10, self::GRIS, false, 'R');
            $pdf->texto($impuesto[1], 455, $y, 107, 10, self::GRIS, false, 'R');
            $y += 16;
        }
        $pdf->caja(338, $y, 234, 32, '#f8f7fa', 'F');
        $pdf->texto('TOTAL', 348, $y + 9, 70, 12, self::AZUL, true);
        $pdf->texto($t['total'], 420, $y + 7, 142, 15, self::AZUL, true, 'R');
        $y += 52;
        if ($t['credito']) {
            $pdf->caja($m, $y, $w, $alto_credito, self::LINEA);
            $pdf->texto('CONDICIONES DE CRÉDITO', 54, $y + 10, 228, 10, self::AZUL, true);
            $f = $y + 30;
            foreach ($condiciones as $etiqueta => $valor) {
                $pdf->texto($etiqueta, 54, $f, 110, 9, self::GRIS);
                $pdf->texto($valor, 164, $f, 118, 9, self::TINTA, true, 'R');
                $f += 15;
            }
            $pdf->texto(self::NOTA_PAGO, 54, $f, 228, 8, self::GRIS);
            if ($abonos) {
                $pdf->texto('Calendario de pagos', 310, $y + 10, 248, 10, self::AZUL, true);
                foreach (array_merge(array(array('No.', 'Vence', 'Monto')), $abonos) as $i => $abono) {
                    $pdf->texto($abono[0], 310, $y + 30 + 15 * $i, 36, 9, self::TINTA, !$i);
                    $pdf->texto($abono[1], 346, $y + 30 + 15 * $i, 92, 9, self::TINTA, !$i);
                    $pdf->texto($abono[2], 438, $y + 30 + 15 * $i, 120, 9, self::TINTA, !$i, 'R');
                }
                $pdf->raya(310, $y + 42, 248, self::LINEA);
            }
            $y += $alto_credito + 10;
        }
        $pdf->caja($m, $y, $w, $alto_notas, self::LINEA);
        $n = $y + 11;
        foreach ($notas as $nota) {
            $n = $pdf->texto($nota, 54, $n, $w - 28, 9, self::GRIS) + 3;
        }

        if ($t['credito']) {
            $y += $alto_notas + 20;
            if ($y + $pdf->alto(self::ACEPTACION, $w, 9) + 105 + $alto_pie > $fin) {
                $otra();
            }
            $y = $pdf->texto(self::ACEPTACION, $m, $y, $w, 9, self::TINTA) + 10;
            foreach (array(array('Nombre:', $m, 80, 300), array('DPI:', 310, 332, 422), array('Fecha:', 432, 464, 572)) as $campo) {
                $pdf->texto($campo[0], $campo[1], $y, $campo[2] - $campo[1], 9, self::TINTA);
                $pdf->raya($campo[2], $y + 9, $campo[3] - $campo[2], self::GRIS);
            }
            $y += 75;
            foreach (array(54 => 'Firma del emisor', 330 => 'Firma del aceptante') as $x => $firma) {
                $pdf->raya($x, $y, 228, self::GRIS);
                $pdf->texto($firma, $x, $y + 4, 228, 9, self::TINTA, false, 'C');
            }
        }

        $y = $fin - $alto_pie;
        $pdf->raya($m, $y, $w, self::LINEA);
        $y = $pdf->texto($t['mensaje'], $m, $y + 12, $w, 11, self::AZUL, true, 'C');
        $pdf->qr($t['url'], 276, $y + 6, 60);
        $pdf->texto($t['url'], $m, $y + 70, $w, 9, self::AZUL, false, 'C');
        return $pdf->Output('S');
    }
}
