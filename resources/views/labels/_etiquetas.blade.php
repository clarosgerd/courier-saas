{{-- Una etiqueta (página 4x6") por pieza de la guía: cada bulto lleva su propio código. --}}
    @foreach ($etiquetas as ['pieza' => $pieza, 'qrDataUri' => $qrDataUri])
    <div class="etiqueta">
        @if ($guia->codigo_ruteo)
        {{-- LOG-11: ciudad destino · hub de tránsito · zona, para clasificar sin consultar el sistema. --}}
        <div class="ruteo">{{ $guia->codigo_ruteo }}</div>
        @endif
        <div class="tracking">{{ $pieza->codigo }}</div>
        <div class="bulto">Bulto {{ $pieza->nro_pieza }} de {{ $guia->total_piezas }}@if ($pieza->peso_kg) · {{ rtrim(rtrim(number_format((float) $pieza->peso_kg, 2), '0'), '.') }} kg @endif</div>
        <div class="qr"><img src="{{ $qrDataUri }}" width="130" height="130"></div>

        <div class="section">
            <div class="label">Destinatario</div>
            <div class="value">{{ $guia->destinatario['nombre'] }}</div>
            <div>{{ $guia->destinatario['telefono'] }}</div>
            <div>{{ $guia->destinatario['direccion'] }}</div>
        </div>

        <div class="section">
            <table>
                <tr>
                    <td>
                        <div class="label">Origen</div>
                        <div class="value">{{ $guia->ciudadOrigen->nombre }}</div>
                    </td>
                    <td>
                        <div class="label">Destino</div>
                        <div class="value">{{ $guia->ciudadDestino->nombre }}</div>
                    </td>
                </tr>
            </table>
        </div>

        <div class="section">
            <table>
                <tr>
                    <td>
                        <div class="label">Pago</div>
                        <div class="value">{{ $guia->modalidad_pago === 'COD' ? 'Contra entrega' : $guia->modalidad_pago }}</div>
                    </td>
                    <td>
                        <div class="label">{{ $guia->modalidad_pago === 'COD' ? 'Monto a cobrar' : '' }}</div>
                        <div class="value">{{ $guia->modalidad_pago === 'COD' ? 'Bs '.number_format((float) $guia->monto_cod, 2) : '' }}</div>
                    </td>
                </tr>
            </table>
        </div>

        <div class="section">
            <div class="label">Remitente</div>
            <div>{{ $guia->remitente['nombre'] }} — {{ $guia->remitente['telefono'] }}</div>
        </div>
    </div>
    @endforeach