<?php

namespace App\Models;

use App\Exceptions\ErrorDeNegocio;
use App\Validacion\CobroDelSaldo;

//Una reserva del huésped, como la necesitan los pagos, con sus reglas: qué se puede pagar, cuánto y hasta cuándo.
//Código puro: no toca la base ni la red, y no mira el reloj (el momento actual se le pasa como 'AAAA-MM-DD HH:MM:SS' en
//UTC, igual que bloqueo_expira_en en la base; el día de hoy, como 'AAAA-MM-DD' de Argentina).
//La arma ReservaRepository::delHuesped con Reserva::desdeFila.
final class Reserva
{
    public const SENA = 'sena';
    public const SALDO = 'saldo';

    //Los datos de la reserva y de su unidad. Los importes son texto con 2 decimales, como los devuelve MySQL.
    public function __construct(
        public readonly int $id,
        public readonly string $estado,
        public readonly ?string $bloqueoExpiraEn,
        public readonly ?int $extiendeReservaId,
        public readonly ?int $cambioDeReservaId,
        public readonly string $importeSena,
        public readonly ?string $montoFaltante,
        public readonly ?string $fechaCobro,
        public readonly mixed $retencionMenosDe15,
        public readonly string $fechaIngreso,
        public readonly string $fechaEgreso,
        public readonly ?int $grupoId,
        public readonly string $unidadNombre,
        public readonly string $horaCheckIn,
        public readonly string $horaCheckOut,
    ) {
    }

    //La arma desde una fila de reservas unida con su unidad (las columnas de ReservaRepository::delHuesped)
    public static function desdeFila(array $fila): self
    {
        $entero = fn ($valor) => $valor === null ? null : (int) $valor;
        return new self(
            (int) $fila['id'],
            $fila['estado'],
            $fila['bloqueo_expira_en'],
            $entero($fila['extiende_reserva_id']),
            $entero($fila['cambio_de_reserva_id']),
            $fila['importe_sena'],
            $fila['monto_faltante'],
            $fila['fecha_cobro'],
            $fila['retencion_menos_de_15'],
            $fila['fecha_ingreso'],
            $fila['fecha_egreso'],
            $entero($fila['grupo_id']),
            $fila['unidad_nombre'],
            $fila['hora_check_in'],
            $fila['hora_check_out'],
        );
    }

    //Las claves que usan las reglas que todavía están en validacion/ (Extension y CambioDeFechas), mientras no se migren
    public function comoFila(): array
    {
        return [
            'id'                   => $this->id,
            'estado'               => $this->estado,
            'bloqueo_expira_en'    => $this->bloqueoExpiraEn,
            'extiende_reserva_id'  => $this->extiendeReservaId,
            'cambio_de_reserva_id' => $this->cambioDeReservaId,
        ];
    }

    //Si es una pendiente a la que se le pasó el plazo para pagar la seña (sus noches ya no están guardadas)
    public function vencida(string $ahora): bool
    {
        //'AAAA-MM-DD HH:MM:SS' se compara como texto
        return $this->estado === 'pendiente' && $this->bloqueoExpiraEn !== null && $this->bloqueoExpiraEn <= $ahora;
    }

    //El estado como lo ve el usuario: una pendiente vencida ya es 'expirada'
    public function estadoVisible(string $ahora): string
    {
        return $this->vencida($ahora) ? 'expirada' : $this->estado;
    }

    //Hasta cuándo se puede pagar la seña, en ISO 8601 UTC ("2026-11-05T20:15:00Z"), o null si no corresponde
    public function venceEnIso(string $ahora): ?string
    {
        if ($this->estado !== 'pendiente' || $this->bloqueoExpiraEn === null || $this->vencida($ahora)) {
            return null;
        }
        return str_replace(' ', 'T', $this->bloqueoExpiraEn) . 'Z';
    }

    //Qué se paga si el front no lo dice: una pendiente paga la seña y cualquier otra el saldo
    public function tipoDePagoQueSigue(): string
    {
        return $this->estado === 'pendiente' ? self::SENA : self::SALDO;
    }

    //Cuánto se paga, en pesos con 2 decimales: la seña o lo que falta del total
    public function monto(string $tipo): string
    {
        return $tipo === self::SENA ? $this->importeSena : $this->montoFaltante;
    }

    //Si la seña fue el total: se reservó con 5 días o menos y no queda saldo (#75)
    public function pagoTotal(): bool
    {
        return $this->montoFaltante !== null && bccomp($this->montoFaltante, '0', 2) === 0;
    }

    //Una unidad de una reserva grupal se paga con las demás, en una sola transacción (ReservasGrupalesController)
    public function problemaDeGrupo(): ?ErrorDeNegocio
    {
        return $this->grupoId === null
            ? null
            : new ErrorDeNegocio('Esta reserva es parte de una reserva grupal: se paga junto con las demás unidades', 409);
    }

    //Por qué no se puede pagar la seña o el saldo según el estado de la reserva, o null si se puede.
    //Las reglas de las extensiones y los cambios de fechas van antes (las revisa PagoService).
    public function problemaParaPagar(string $tipo, string $ahora): ?ErrorDeNegocio
    {
        $estado = $this->estadoVisible($ahora);
        if ($estado === 'expirada') {
            return new ErrorDeNegocio('Se venció el plazo para pagar la seña y las fechas se liberaron. Si siguen libres, podés volver a reservar', 409);
        }
        if ($estado === 'cancelada') {
            return new ErrorDeNegocio('Esa reserva está cancelada', 409);
        }
        if ($tipo === self::SENA) {
            $mensaje = match ($estado) {
                'pendiente'                => null,
                'confirmada', 'finalizada' => 'La seña de esa reserva ya está pagada',
                default                    => 'Esa reserva no se puede pagar',
            };
        } else {
            $mensaje = match (true) {
                $estado === 'pendiente'  => 'Primero tenés que pagar la seña',
                $estado === 'finalizada' => 'Esa estadía ya terminó',
                $estado !== 'confirmada' => 'Esa reserva no se puede pagar',
                $this->montoFaltante === null || bccomp($this->montoFaltante, '0', 2) <= 0
                                         => 'El saldo de esa reserva ya está pagado',
                default                  => null,
            };
        }
        return $mensaje === null ? null : new ErrorDeNegocio($mensaje, 409);
    }

    //El último día para pagar el saldo (decisión #75: la fecha de cobro, sin gracia), el mismo que anuncian los
    //recordatorios y que usa la cancelación automática. null en las reservas viejas sin fecha_cobro.
    public function limiteDelSaldo(): ?string
    {
        return $this->fechaCobro === null ? null : CobroDelSaldo::limiteDePago($this->fechaCobro, $this->fechaIngreso);
    }

    //Si ya pasó el día de cobro del saldo sin pagarlo (RF-26). $hoy: 'AAAA-MM-DD' de Argentina.
    public function saldoVencido(string $hoy): bool
    {
        return $this->fechaCobro !== null && $this->fechaCobro < $hoy;
    }

    //Lo que falta pagar, para el mail de la seña (decisiones #23 y #75): null si ya está todo pagado o no tiene fecha de cobro
    public function saldoDelAviso(): ?array
    {
        $limite = $this->limiteDelSaldo();
        if ($limite === null || bccomp($this->montoFaltante, '0', 2) <= 0) {
            return null;
        }
        return ['monto' => $this->montoFaltante, 'fecha_cobro' => $this->fechaCobro, 'limite' => $limite,
                'retencion' => $this->retencionMenosDe15];
    }

    //Los horarios de la unidad, para los mails: desde qué hora puede entrar y hasta cuándo quedarse ("14:00")
    public function horarios(): array
    {
        return ['check_in' => substr($this->horaCheckIn, 0, 5), 'check_out' => substr($this->horaCheckOut, 0, 5)];
    }
}
