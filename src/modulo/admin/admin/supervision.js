'use strict';
(() => {
  const $ = id => document.getElementById(id);
  const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[ch]);
  const areaName = area => ({PRODUCTOS_QUIMICOS:'Productos Químicos',TRATAMIENTO_AGUA:'Tratamiento de Agua'})[area] || area || 'Sin área';
  let api, context, saving = false;
  const current = () => Number($('supervisionJefe').value);
  const message = text => { $('supervisionMensaje').textContent=text; };
  const assignments = () => new Map(context.asignacionesActivas.map(a=>[Number(a.vendedor_usuario_id),Number(a.supervisor_usuario_id)]));

  function draw() {
    const supervisor=current();
    const owners=assignments();
    const headNames=new Map(context.supervisores.map(s=>[Number(s.id),s.nombre]));
    const team=context.vendedoresElegibles.filter(v=>owners.get(Number(v.id))===supervisor);
    const available=context.vendedoresElegibles.filter(v=>Number(v.id)!==supervisor && owners.get(Number(v.id))!==supervisor);
    const areas={};
    for(const vendor of team){const name=areaName(vendor.area);areas[name]=(areas[name]||0)+1;}
    $('supervisionResumen').textContent=supervisor?[`Vendedores asignados: ${team.length}`,...Object.entries(areas).map(([name,n])=>`${name}: ${n}`)].join(' · '):'';
    function rows(users,checked) {
      if(!supervisor)return '';
      if(!users.length)return '<p>Sin vendedores.</p>';
      return '<table class="admin-table"><thead><tr><th>Asignar</th><th>Vendedor</th><th>Área</th><th>Códigos</th><th>Asignación actual</th></tr></thead><tbody>'+users.map(v=>{
        const owner=owners.get(Number(v.id));
        return `<tr><td><input type="checkbox" aria-label="Asignar ${esc(v.nombre)}" value="${Number(v.id)}" data-supervision-vendedor ${checked?'checked':''}></td>
          <th scope="row">${esc(v.nombre)}</th><td>${esc(areaName(v.area))}</td><td>${v.codigos.map(c=>`${esc(c.cod_vendedor)} ${esc(c.tipo)}`).join(' · ')}</td>
          <td>${owner?esc(headNames.get(owner)||`Jefe #${owner}`):'Disponible'}</td></tr>`;
      }).join('')+'</tbody></table>';
    }
    $('supervisionEquipo').innerHTML=rows(team,true);
    $('supervisionDisponibles').innerHTML=rows(available,false);
    $('supervisionGuardar').disabled=!supervisor||saving;
  }

  window.cargarSupervisionComercial = async request => {
    api=request;
    const select=$('supervisionJefe');
    $('supervisionGuardar').disabled=true;
    message('Cargando supervisión…');
    try{
      context=await api('/jefatura-comercial/contexto');
      const previous=select.value;
      select.replaceChildren(new Option('Seleccione...',''),...context.supervisores.map(s=>new Option(s.nombre,String(s.id))));
      if([...select.options].some(o=>o.value===previous))select.value=previous;
      select.onchange=draw;
      $('supervisionGuardar').onclick=save;
      message(context.supervisores.length?'':'Sin usuarios activos con perfil Jefe Comercial.');
      draw();
    }catch(error){message(error.message);}
  };

  async function save() {
    const supervisor=current();
    if(saving||!supervisor)return;
    const ids=[...$('supervisionComercial').querySelectorAll('[data-supervision-vendedor]:checked')].map(input=>Number(input.value));
    const owners=assignments();
    const transfers=ids.filter(id=>owners.has(id)&&owners.get(id)!==supervisor).length;
    if(transfers&&!window.confirm(`Se reasignarán ${transfers} vendedores de otros equipos. ¿Continuar?`))return;
    saving=true;
    $('supervisionGuardar').disabled=true;
    $('supervisionJefe').disabled=true;
    try{
      context=await api(`/jefatura-comercial/${supervisor}/supervision`,{method:'PUT',body:JSON.stringify({vendedor_usuario_ids:ids})});
      message('Equipo guardado.');
    }catch(error){message(error.message);}
    finally{saving=false;$('supervisionJefe').disabled=false;draw();}
  }
})();
