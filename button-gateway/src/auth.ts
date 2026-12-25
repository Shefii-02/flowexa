import { NextFunction, Request, Response } from 'express'

export function requireApiKey(key: () => string) {
  return (req: Request, res: Response, next: NextFunction) => {
    const expected = key()
    if (!expected || req.header('X-API-Key') !== expected) return res.status(401).json({ ok: false, error: 'unauthorized' })
    next()
  }
}
