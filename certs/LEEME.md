Coloca aquí los certificados que necesiten las conexiones TLS (se montan en /certs dentro de los contenedores).

- TiDB Cloud: descarga el CA desde la consola ("Connect" > "CA cert") o usa el bundle del sistema
  (`/etc/ssl/certs/ca-certificates.crt`, ya incluido en la imagen). Ejemplo en .env:
  `TIDB_SSL_CA=/etc/ssl/certs/ca-certificates.crt`
- MongoDB Atlas: no necesita archivo; la URI `mongodb+srv://` ya usa TLS.
