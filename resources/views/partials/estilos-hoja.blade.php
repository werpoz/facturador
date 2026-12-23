    <style>
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; color: #111; margin: 0; background: #e5e7eb; font-size: 12px; }
        .hoja { background: #fff; margin: 16px auto; padding: 28px; width: 210mm; min-height: 297mm; }
        .ticket .hoja { width: 80mm; min-height: auto; padding: 8px; font-size: 11px; }
        .cabecera { display: flex; justify-content: space-between; gap: 16px; align-items: flex-start; }
        .ticket .cabecera { flex-direction: column; align-items: center; text-align: center; }
        .emisor h1 { font-size: 16px; margin: 0 0 4px; }
        .caja { border: 2px solid #111; border-radius: 6px; padding: 10px 16px; text-align: center; min-width: 230px; }
        .caja div { font-weight: bold; margin: 3px 0; }
        .ticket .caja { border: 0; border-top: 1px dashed #111; border-bottom: 1px dashed #111; border-radius: 0; width: 100%; min-width: 0; }
        .datos { margin: 16px 0; border: 1px solid #ccc; border-radius: 6px; padding: 10px; display: grid; grid-template-columns: 140px 1fr; gap: 3px 8px; }
        .ticket .datos { border: 0; padding: 4px 0; grid-template-columns: 70px 1fr; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #111; color: #fff; padding: 6px; text-align: left; font-size: 11px; }
        td { padding: 5px 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .ticket th { background: none; color: #111; border-bottom: 1px dashed #111; padding: 3px 2px; }
        .ticket td { padding: 3px 2px; border-bottom: 0; }
        .num { text-align: right; white-space: nowrap; }
        .afectacion { font-size: 10px; color: #555; }
        th small { font-weight: normal; }
        .pie { display: flex; justify-content: space-between; gap: 16px; margin-top: 16px; }
        .ticket .pie { flex-direction: column-reverse; align-items: center; }
        .totales { width: 260px; }
        .ticket .totales { width: 100%; }
        .totales td { border: 0; padding: 2px 6px; }
        .totales .total td { font-size: 14px; font-weight: bold; border-top: 2px solid #111; }
        .letras { margin-top: 10px; font-weight: bold; }
        .legal { font-size: 10px; color: #444; margin-top: 12px; }
        .ticket .legal, .ticket .letras { text-align: center; }
        .acciones { text-align: center; padding: 12px; }
        .acciones a, .acciones button { margin: 0 4px; padding: 8px 14px; border-radius: 6px; border: 1px solid #111; background: #fff; cursor: pointer; text-decoration: none; color: #111; font-size: 13px; }
        .acciones button { background: #111; color: #fff; }
        #qr svg { width: 110px; height: 110px; display: block; }
        .advertencia { border: 3px solid #c00; color: #c00; font-weight: bold; text-align: center; padding: 8px; margin-bottom: 14px; font-size: 14px; letter-spacing: .5px; }
        .ticket .advertencia { font-size: 11px; padding: 5px; }
        .hoja { position: relative; overflow: hidden; }
        .marca { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; z-index: 5; }
        .marca span { transform: rotate(-32deg); font-size: 64px; font-weight: 900; color: rgba(204, 0, 0, .13); white-space: nowrap; text-align: center; line-height: 1.1; }
        .ticket .marca span { font-size: 26px; }
        @media print {
            body { background: #fff; }
            .acciones { display: none; }
            .hoja { margin: 0; box-shadow: none; }
            @page { size: {{ $formato === 'ticket' ? '80mm auto' : 'A4' }}; margin: {{ $formato === 'ticket' ? '0' : '10mm' }}; }
            .a4 .hoja { width: auto; min-height: auto; padding: 0; }
        }
    </style>
