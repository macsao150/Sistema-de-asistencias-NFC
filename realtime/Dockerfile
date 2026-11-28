FROM node:22-alpine
WORKDIR /app
COPY package.json package-lock.json* ./
RUN npm install --omit=dev --no-audit --no-fund
COPY server.js ./
USER node
EXPOSE 8081
HEALTHCHECK --interval=20s --timeout=3s CMD wget -qO- http://localhost:8081/salud || exit 1
CMD ["node", "server.js"]
