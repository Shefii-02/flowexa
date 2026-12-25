export const config = {
  port: Number(process.env.PORT ?? 3100),
  apiKey: process.env.GATEWAY_API_KEY ?? '',
  webhookUrl: process.env.GATEWAY_WEBHOOK_URL ?? '',
  webhookSecret: process.env.GATEWAY_WEBHOOK_SECRET ?? '',
  dataDir: process.env.DATA_DIR ?? './data',
}
