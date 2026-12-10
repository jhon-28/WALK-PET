// Walk-Pet: la sesión se guarda en el servidor (PHP) y todos los datos se leen y escriben en MySQL con api.php.
// Utilidad para buscar elementos HTML por su identificador.
const $ = id => document.getElementById(id);
// Convierte caracteres especiales en entidades HTML para mostrar texto de forma segura.
const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
// Lee el valor de un campo y elimina espacios sobrantes al inicio y al final.
const val = id => $(id).value.trim();
// Devuelve el nombre visible correspondiente al rol.
const rolTxt = r => ({ dueno: 'Dueño de mascota', paseador: 'Paseador', admin: 'Administrador' }[r] || r);
// Da formato de fecha corta a una fecha de MySQL.
const fecha = s => s ? new Date(s.replace(' ', 'T')).toLocaleDateString('es-CO') : '';
// Muestra un mensaje y aplica o quita el estilo de error.
const aviso = (id, texto, error) => { const e = $(id); e.textContent = texto; e.classList.toggle('error', !!error); e.classList.remove('oculto'); };
// Muestra u oculta un bloque y activa o desactiva sus campos (los ocultos no deben bloquear el envío).
const bloque = (id, on) => {
    $(id).classList.toggle('oculto', !on);
    $(id).querySelectorAll('input,select,textarea').forEach(e => e.disabled = !on);
};

// Llama a api.php. Devuelve el JSON; si falla, lanza Error con el mensaje del servidor.
async function api(accion, datos = {}) {
    let r;
    try {
        r = await fetch('api.php?accion=' + accion, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(datos) });
    } catch {
        throw new Error('No se pudo conectar con el servidor. Revisa que Apache y MySQL estén encendidos.');
    }
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.error || 'No se pudo completar la acción.');
    return j;
}

// Usuario con la sesión iniciada (lo devuelve el servidor) y lista que se muestra en pantalla.
let yo = null, items = [];

/* ---------- Ventana de acceso ---------- */
// Abre la ventana indicada y muestra inicialmente el inicio de sesión.
function mostrar(id) { $(id).classList.remove('oculto'); cambiarTab('login'); }
// Oculta la ventana de inicio de sesión y registro.
function cerrarAuth() { $('s-login').classList.add('oculto'); }

// Cambia entre las pestañas de acceso y registro, y actualiza sus mensajes.
function cambiarTab(tipo) {
    const login = tipo === 'login';
    $('form-login').classList.toggle('oculto', !login);
    $('form-registro').classList.toggle('oculto', login);
    $('tab-login').classList.toggle('activo', login);
    $('tab-registro').classList.toggle('activo', !login);
    $('msg-auth').classList.add('oculto');
}

// Detiene el envío HTML habitual y ejecuta el registro o el inicio de sesión.
function procesarFormulario(event, accion) {
    event.preventDefault();
    accion === 'Registro' ? registrar() : iniciarSesion();
}

// Comprueba los datos y crea una cuenta de dueño de mascota.
async function registrar() {
    const correo = val('reg-email').toLowerCase();
    if ($('reg-password').value !== $('reg-confirm').value) return aviso('msg-auth', 'Las contraseñas no coinciden. Verifica e intenta de nuevo.', true);

    const u = {
        nombre: val('reg-name'), telefono: val('reg-phone'), correo, password: $('reg-password').value,
        mascota: { nombre: val('pet-name'), tipo: val('pet-type'), edad: val('pet-age'), tamano: val('pet-size'), notas: val('pet-notes') }
    };
    // Guarda en la base de datos; si falla, no se crea la cuenta.
    try { await api('registro', u); } catch (e) { return aviso('msg-auth', e.message, true); }

    // Limpia el formulario y vuelve al acceso con el correo registrado ya escrito.
    document.querySelector('#form-registro form').reset();
    cambiarTab('login'); // después de registrarse, a iniciar sesión
    $('login-email').value = correo;
    $('login-password').focus();
    aviso('msg-auth', 'Cuenta creada. Inicia sesión para continuar.');
}

// Pide al servidor validar las credenciales; si son correctas, abre la aplicación.
async function iniciarSesion() {
    try {
        yo = (await api('login', { correo: val('login-email').toLowerCase(), password: $('login-password').value })).usuario;
    } catch (e) { return aviso('msg-auth', e.message, true); }
    document.querySelector('#form-login form').reset();
    cerrarAuth();
    abrirApp();
}

// Finaliza la sesión y vuelve a la pantalla de inicio.
function cerrarSesion() {
    api('logout').catch(() => { });
    yo = null;
    cerrarPerfil();
    $('app').classList.add('oculto');
    $('landing').classList.remove('oculto');
    scrollTo(0, 0);
}

/* ---------- App ---------- */
// Muestra la app y ajusta la vista de acuerdo con el rol del usuario.
function abrirApp() {
    const admin = yo.rol === 'admin', dueno = yo.rol === 'dueno';
    $('landing').classList.add('oculto');
    $('app').classList.remove('oculto');
    $('app-card').classList.toggle('ancho', admin);
    $('vista-usuario').classList.toggle('oculto', admin);
    $('vista-admin').classList.toggle('oculto', !admin);
    pintarCabecera();
    if (admin) return cargarAdmin();
    $('titulo-lista').textContent = dueno ? 'Paseadores disponibles' : 'Mascotas que necesitan paseo';
    $('sub-lista').textContent = dueno ? 'Elige un paseador y envíale tu solicitud.' : 'Acepta los paseos que se ajusten a tu agenda.';
    cargarLista();
}

// Actualiza el nombre, el rol y la inicial del avatar de la cabecera.
function pintarCabecera() {
    $('app-nombre').textContent = yo.nombre;
    $('app-rol').textContent = rolTxt(yo.rol);
    $('app-avatar').textContent = yo.nombre[0].toUpperCase();
}

// Pide al servidor la lista que corresponde al rol (paseadores o mascotas) y la dibuja.
async function cargarLista() {
    try { items = (await api('lista')).items; }
    catch (e) { items = []; $('lista').innerHTML = `<p>${esc(e.message)}</p>`; return; }
    pintarLista();
}

// El dueño ve paseadores y el paseador ve mascotas; crea una tarjeta por cada perfil disponible.
function pintarLista() {
    const dueno = yo.rol === 'dueno';
    const [boton, listo] = dueno ? ['Solicitar paseo', 'Solicitud enviada'] : ['Aceptar paseo', 'Paseo aceptado'];
    $('lista').innerHTML = items.map(x => {
        const lineas = dueno ? ['Experiencia: ' + x.experiencia, x.descripcion] : [`${x.tipo} · ${x.edad} años · ${x.tamano}`, x.notas, 'Dueño: ' + x.dueno];
        const hecho = Number(x.hecho) === 1;
        return `<article class="tarjeta">
            <h3>${esc(x.nombre)}</h3>
            ${lineas.filter(Boolean).map(l => `<p>${esc(l)}</p>`).join('')}
            ${dueno ? `<p class="dato">$${Number(x.tarifa).toLocaleString('es-CO')} por paseo</p>` : ''}
            <button type="button" data-id="${esc(x.id)}" ${hecho ? 'disabled' : ''}>${hecho ? listo : boton}</button>
        </article>`;
    }).join('') || `<p>${dueno ? 'Aún no hay paseadores disponibles. Aparecerán aquí cuando un administrador apruebe a los primeros.' : 'Aún no hay mascotas registradas.'}</p>`;
}

$('lista').onclick = async e => {
    // Ignora clics fuera de los botones de solicitud o aceptación.
    const b = e.target.closest('button[data-id]');
    if (!b) return;
    // Guarda la solicitud y marca la tarjeta solo si el servidor la aceptó.
    b.disabled = true;
    try {
        await api('solicitud', { a: Number(b.dataset.id) });
        items.find(x => String(x.id) === b.dataset.id).hecho = 1;
        pintarLista();
    } catch (err) { b.disabled = false; alert(err.message); }
};

/* ---------- Perfil ---------- */
// Rellena los campos con los datos actuales y muestra la ventana del perfil según el rol.
function abrirPerfil() {
    const dueno = yo.rol === 'dueno', paseador = yo.rol === 'paseador';
    $('perfil-nombre').value = yo.nombre;
    $('perfil-telefono').value = yo.telefono;
    $('perfil-correo').value = yo.correo;
    $('perfil-pass').value = $('perfil-pass2').value = '';
    $('perfil-rol').textContent = rolTxt(yo.rol);

    bloque('perfil-dueno', dueno);
    if (dueno && yo.mascota) {
        const m = yo.mascota;
        $('perfil-pet-name').value = m.nombre; $('perfil-pet-type').value = m.tipo; $('perfil-pet-age').value = m.edad;
        $('perfil-pet-size').value = m.tamano; $('perfil-pet-notes').value = m.notas || '';
    }
    bloque('perfil-paseador', paseador);
    if (paseador && yo.paseador) {
        const p = yo.paseador;
        $('perfil-exp').value = p.experiencia; $('perfil-tarifa').value = p.tarifa; $('perfil-desc').value = p.descripcion || '';
    }
    $('perfil-quiero').classList.toggle('oculto', !dueno);
    if (dueno) pintarSolicitudPaseador();

    $('msg-perfil').classList.add('oculto');
    $('s-perfil').classList.remove('oculto');
}
// Cierra la ventana del perfil.
function cerrarPerfil() { $('s-perfil').classList.add('oculto'); }

// Guarda todos los datos editados (cuenta, contraseña y datos del rol) y refresca la cabecera.
async function guardarPerfil(event) {
    event.preventDefault();
    if ($('perfil-pass').value !== $('perfil-pass2').value) return aviso('msg-perfil', 'Las contraseñas nuevas no coinciden.', true);
    const datos = { nombre: val('perfil-nombre'), telefono: val('perfil-telefono'), correo: val('perfil-correo').toLowerCase(), password: $('perfil-pass').value };
    if (yo.rol === 'dueno') datos.mascota = { nombre: val('perfil-pet-name'), tipo: val('perfil-pet-type'), edad: val('perfil-pet-age'), tamano: val('perfil-pet-size'), notas: val('perfil-pet-notes') };
    if (yo.rol === 'paseador') Object.assign(datos, { experiencia: val('perfil-exp'), tarifa: Number(val('perfil-tarifa')), descripcion: val('perfil-desc') });

    try { yo = (await api('perfil', datos)).usuario; } catch (e) { return aviso('msg-perfil', e.message, true); }
    $('perfil-pass').value = $('perfil-pass2').value = '';
    pintarCabecera();
    aviso('msg-perfil', 'Cambios guardados.');
}

/* ---------- Quiero ser paseador ---------- */
// Muestra el estado de la solicitud del dueño y el botón o formulario que corresponda.
function pintarSolicitudPaseador() {
    const s = yo.solicitud_paseador;
    const textos = {
        ninguna: 'Si te gustan los paseos, puedes pedir ser paseador. Un administrador revisará tu solicitud.',
        pendiente: 'Tu solicitud está en revisión. Cuando un administrador la apruebe, tu cuenta pasará a ser de paseador.',
        rechazada: 'Tu solicitud anterior no fue aprobada. Puedes enviar una nueva.'
    };
    $('quiero-estado').textContent = textos[s ? s.estado : 'ninguna'];
    $('btn-quiero').classList.toggle('oculto', !!s && s.estado === 'pendiente');
    $('btn-quiero').textContent = s ? 'Volver a solicitar' : 'Quiero ser paseador';
    bloque('form-quiero', false);
    if (s) { $('q-exp').value = s.experiencia; $('q-tarifa').value = s.tarifa; $('q-desc').value = s.descripcion || ''; }
}
// Muestra el formulario con los datos de paseador.
function mostrarFormPaseador() {
    $('btn-quiero').classList.add('oculto');
    bloque('form-quiero', true);
}
// Envía la solicitud al administrador.
async function enviarSolicitudPaseador(event) {
    event.preventDefault();
    const datos = { experiencia: val('q-exp'), tarifa: Number(val('q-tarifa')), descripcion: val('q-desc') };
    try { await api('quiero_paseador', datos); } catch (e) { return aviso('msg-perfil', e.message, true); }
    yo.solicitud_paseador = { estado: 'pendiente', ...datos };
    pintarSolicitudPaseador();
    aviso('msg-perfil', 'Solicitud enviada. Un administrador la revisará pronto.');
}

/* ---------- Administrador ---------- */
// Construye una tabla HTML; "filas" ya trae cada <tr> armado.
const tabla = (cabeceras, filas, vacio) => !filas.length ? `<p class="vacio">${vacio}</p>` :
    `<div class="tabla-wrap"><table class="tabla"><thead><tr>${cabeceras.join('')}</tr></thead><tbody>${filas.join('')}</tbody></table></div>`;
const fila = celdas => `<tr>${celdas.map(c => `<td>${esc(c)}</td>`).join('')}</tr>`;

// Pide al servidor el resumen y dibuja las cuatro tablas.
async function cargarAdmin() {
    let r;
    try { r = await api('admin_resumen'); } catch (e) { return aviso('adm-msg', e.message, true); }
    $('adm-msg').classList.add('oculto');
    $('adm-fecha').textContent = 'Generado el ' + new Date().toLocaleString('es-CO');
    $('n-aspirantes').textContent = r.aspirantes.length;
    $('n-duenos').textContent = r.duenos.length;
    $('n-mascotas').textContent = r.mascotas.length;
    $('n-paseadores').textContent = r.paseadores.length;

    $('adm-aspirantes').innerHTML = tabla(
        ['<th>Nombre</th>', '<th>Teléfono</th>', '<th>Correo</th>', '<th>Experiencia</th>', '<th>Tarifa</th>', '<th>Sobre él/ella</th>', '<th>Solicitó</th>', '<th class="no-imprimir">Acción</th>'],
        r.aspirantes.map(a => `<tr>${[a.nombre, a.telefono, a.correo, a.experiencia, '$' + Number(a.tarifa).toLocaleString('es-CO'), a.descripcion, fecha(a.creado_en)].map(c => `<td>${esc(c)}</td>`).join('')}
            <td class="no-imprimir acciones">
                <button type="button" class="btn-ok" data-id="${esc(a.id)}" data-dec="aprobar">Aprobar</button>
                <button type="button" class="btn-no" data-id="${esc(a.id)}" data-dec="rechazar">Rechazar</button>
            </td></tr>`),
        'No hay solicitudes pendientes.');
    $('adm-duenos').innerHTML = tabla(
        ['<th>Nombre</th>', '<th>Teléfono</th>', '<th>Correo</th>', '<th>Registro</th>'],
        r.duenos.map(u => fila([u.nombre, u.telefono, u.correo, fecha(u.creado_en)])), 'Aún no hay dueños registrados.');
    $('adm-mascotas').innerHTML = tabla(
        ['<th>Mascota</th>', '<th>Especie y raza</th>', '<th>Edad</th>', '<th>Tamaño</th>', '<th>Notas</th>', '<th>Dueño</th>'],
        r.mascotas.map(m => fila([m.nombre, m.tipo, m.edad + ' años', m.tamano, m.notas, m.dueno])), 'Aún no hay mascotas registradas.');
    $('adm-paseadores').innerHTML = tabla(
        ['<th>Nombre</th>', '<th>Teléfono</th>', '<th>Correo</th>', '<th>Experiencia</th>', '<th>Tarifa</th>', '<th>Desde</th>'],
        r.paseadores.map(p => fila([p.nombre, p.telefono, p.correo, p.experiencia, '$' + Number(p.tarifa).toLocaleString('es-CO'), fecha(p.creado_en)])), 'Aún no hay paseadores activos.');
}

// Aprueba o rechaza una solicitud; al aprobar, la persona pasa a la tabla de paseadores.
$('adm-aspirantes').onclick = async e => {
    const b = e.target.closest('button[data-dec]');
    if (!b) return;
    b.parentElement.querySelectorAll('button').forEach(x => x.disabled = true);
    try { await api('admin_decidir', { usuario_id: Number(b.dataset.id), decision: b.dataset.dec }); }
    catch (err) { aviso('adm-msg', err.message, true); }
    cargarAdmin();
};

/* ---------- Inicio ---------- */
// Si el servidor ya tiene una sesión abierta (por ejemplo, al recargar la página), entra directamente a la app.
api('sesion').then(j => { if (j.usuario) { yo = j.usuario; abrirApp(); } }).catch(() => { });