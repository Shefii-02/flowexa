module.exports = { preset: 'ts-jest', testEnvironment: 'node', roots: ['<rootDir>/src'], moduleNameMapper: { '^@whiskeysockets/baileys$': '<rootDir>/src/__mocks__/baileys.ts' } }
