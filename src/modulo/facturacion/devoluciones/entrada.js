const estadoEntrada = document.getElementById('estado-entrada');

function cargarScript(ruta) {
  return new Promise((resolver, rechazar) => {
    const script = document.createElement('script');
    script.src = new URL(ruta, import.meta.url);
    script.onload = resolver;
    script.onerror = rechazar;
    document.body.append(script);
  });
}

try {
  const respuesta = await fetch(new URL('index.html', import.meta.url));
  if (!respuesta.ok) throw new Error('Estructura de Devoluciones no disponible');
  const estructura = new DOMParser().parseFromString(await respuesta.text(), 'text/html');
  const partes = ['#sidebar', '.main-wrapper', '#modal-accion'].map(selector => estructura.querySelector(selector));
  if (partes.some(parte => !parte)) throw new Error('Estructura de Devoluciones incompleta');
  estadoEntrada.before(...partes.map(parte => document.importNode(parte, true)));
  estadoEntrada.hidden = true;
  await cargarScript('../../../assets/js/app-sidebar.js?v=1.1.7');
  await cargarScript('../../../assets/js/inactividad.js?v=3.0.0');
  await import('./devoluciones.js');
} catch {
  estadoEntrada.hidden = false;
  estadoEntrada.textContent = 'No se pudo abrir Devoluciones. Recarga la página para reintentar.';
}
