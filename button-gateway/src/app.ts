import express, { Express } from 'express'
import { requireApiKey } from './auth'
import { config } from './config'
import { sessionRoutes } from './routes'
import { SessionManager } from './sessions'

export function createApp(deps: { sessions: SessionManager; apiKey?: () => string }): Express {
  const app = express()
  app.use(express.json({ limit: '1mb' }))
  app.get('/health', (_req, res) => res.json({ ok: true }))
  app.use('/sessions', requireApiKey(deps.apiKey ?? (() => config.apiKey)), sessionRoutes(deps.sessions))
  return app
}
