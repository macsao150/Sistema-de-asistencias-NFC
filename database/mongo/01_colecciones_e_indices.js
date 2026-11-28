// =====================================================================
//  01 · Colecciones e índices de MongoDB Atlas
//
//  Ejecútalo con mongosh (la URI es la misma de MONGO_URI en .env):
//    mongosh "mongodb+srv://<usuario>:<contraseña>@<cluster>.mongodb.net/asistencias" 01_colecciones_e_indices.js
//  o pégalo en la pestaña "Mongosh" de Atlas / MongoDB Compass.
//
//  Es idempotente: se puede ejecutar varias veces.
//  El backend también crea los índices al arrancar (php spark mongo:indices);
//  este script además agrega validación de estructura a cada colección.
//
//  La validación usa validationAction "warn": un documento que no cumpla se
//  guarda igual y queda anotado en el log de MongoDB. Así una diferencia de
//  esquema nunca hace perder evidencia de asistencia. Cámbialo a "error"
//  cuando quieras que MongoDB rechace documentos mal formados.
// =====================================================================

const NOMBRE_BD = 'asistencias'; // igual que MONGO_DATABASE
const bd = db.getSiblingDB(NOMBRE_BD);

const fecha = { bsonType: 'date' };
const texto = { bsonType: 'string' };
const entero = { bsonType: ['int', 'long', 'null'] };

const colecciones = {
  // Cada lectura NFC que llega de una estación (con la foto si quedó pendiente).
  evento_lectura_nfc: {
    esquema: {
      required: ['identificador_unico', 'uid_tarjeta', 'dispositivo', 'marca_tiempo', 'estado_consolidacion'],
      properties: {
        identificador_unico: texto,
        uid_tarjeta: texto,
        dispositivo: texto,
        sensor_id: entero,
        marca_tiempo: fecha,
        estado_consolidacion: { enum: ['consolidado', 'rechazado', 'reintentar', 'pendiente_consolidar'] },
        asistencia_id: entero,
        imagen_base64: { bsonType: ['string', 'null'] },
      },
    },
    indices: [
      [{ identificador_unico: 1 }, { unique: true, name: 'uq_identificador' }],
      [{ estado_consolidacion: 1, marca_tiempo: 1 }, { name: 'ix_pendientes' }],
      [{ uid_tarjeta: 1, marca_tiempo: -1 }, { name: 'ix_tarjeta' }],
    ],
  },
  // Resultado de CompreFace por evento.
  verificacion_facial: {
    esquema: {
      required: ['evento_id', 'resultado', 'marca_tiempo'],
      properties: {
        evento_id: { bsonType: ['objectId', 'string'] },
        resultado: { enum: ['coincide', 'no_coincide', 'no_concluyente', 'sin_registro_facial', 'servicio_no_disponible', 'sin_captura'] },
        sujeto_compreface: { bsonType: ['string', 'null'] },
        confianza: { bsonType: ['double', 'int', 'null'] },
        coincide_con_tarjeta: { bsonType: ['bool', 'null'] },
        marca_tiempo: fecha,
      },
    },
    indices: [[{ evento_id: 1 }, { unique: true, name: 'uq_evento' }]],
  },
  // Auditoría: quién cambió qué, cuándo y por qué.
  bitacora_auditoria: {
    esquema: {
      required: ['accion', 'marca_tiempo'],
      properties: {
        identificador_unico: texto,
        usuario_id: entero,
        usuario_nombre: { bsonType: ['string', 'null'] },
        accion: texto,
        entidad_afectada: { bsonType: ['string', 'null'] },
        detalle: { bsonType: ['string', 'null'] },
        motivo: { bsonType: ['string', 'null'] },
        marca_tiempo: fecha,
      },
    },
    indices: [
      [{ marca_tiempo: -1 }, { name: 'ix_fecha' }],
      [{ identificador_unico: 1 }, { unique: true, sparse: true, name: 'uq_identificador' }],
    ],
  },
  // Latidos de las estaciones.
  telemetria_sensor: {
    esquema: {
      required: ['dispositivo', 'marca_tiempo'],
      properties: { dispositivo: texto, sensor_id: entero, estado_conexion: { bsonType: ['string', 'null'] }, marca_tiempo: fecha },
    },
    indices: [[{ sensor_id: 1, marca_tiempo: -1 }, { name: 'ix_sensor' }]],
    // Opcional: borrar telemetría con más de 90 días.
    ttlDias: 90,
  },
  // Alertas de seguridad (suplantación, tarjeta bloqueada o sin asignar).
  alerta: {
    esquema: {
      required: ['tipo', 'mensaje', 'atendida', 'marca_tiempo'],
      properties: {
        tipo: { enum: ['suplantacion', 'tarjeta_bloqueada', 'tarjeta_no_asignada'] },
        mensaje: texto,
        atendida: { bsonType: 'bool' },
        marca_tiempo: fecha,
      },
    },
    indices: [
      [{ atendida: 1, marca_tiempo: -1 }, { name: 'ix_pendientes' }],
      [{ identificador_unico: 1 }, { unique: true, sparse: true, name: 'uq_identificador' }],
    ],
  },
};

const existentes = bd.getCollectionNames();
for (const [nombre, c] of Object.entries(colecciones)) {
  const validator = { $jsonSchema: { bsonType: 'object', ...c.esquema } };
  if (existentes.includes(nombre)) {
    bd.runCommand({ collMod: nombre, validator, validationLevel: 'moderate', validationAction: 'warn' });
  } else {
    bd.createCollection(nombre, { validator, validationLevel: 'moderate', validationAction: 'warn' });
  }
  for (const [llave, opciones] of c.indices) {
    // Si ya existe un índice con las mismas llaves (p. ej. creado por el backend) se respeta.
    const yaExiste = bd.getCollection(nombre).getIndexes().some((i) => JSON.stringify(i.key) === JSON.stringify(llave));
    if (!yaExiste) bd.getCollection(nombre).createIndex(llave, opciones);
  }
  if (c.ttlDias) {
    const yaTtl = bd.getCollection(nombre).getIndexes().some((i) => i.expireAfterSeconds !== undefined);
    if (!yaTtl) bd.getCollection(nombre).createIndex({ marca_tiempo: 1 }, { expireAfterSeconds: c.ttlDias * 86400, name: 'ttl_marca_tiempo' });
  }
  print(`✔ ${nombre}: ${bd.getCollection(nombre).getIndexes().length} índices`);
}
print(`Listo. Base "${NOMBRE_BD}" preparada.`);
