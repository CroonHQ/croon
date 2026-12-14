/**
 * Serves a fresh, not yet installed Croon for one end-to-end test worker, on
 * the port in `E2E_SERVER_PORT`.
 *
 * The installation folder is temporary (`installation.ts`), and each test
 * project starts it afresh (`test.ts`).
 */
import { spawn } from 'node:child_process'
import { rmSync } from 'node:fs'
import { join } from 'node:path'
import { createServer, type IncomingHttpHeaders } from 'node:http'
import { createInterface } from 'node:readline'
import { installationRoot as root, layOutInstallation, port, receiverPort } from './installation.ts'

// A run that was stopped abruptly may have left its installation behind.
layOutInstallation(root)

const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', root, join(root, 'serve.php')], {
  stdio: ['ignore', 'inherit', 'pipe'],
})

// Forward PHP errors, not the built-in server's access log.
const accessLog = /\] \S+:\d+ (Accepted|Closing|\[\d{3}\]: )/

createInterface({ input: server.stderr }).on('line', (line) => {
  if (!accessLog.test(line)) {
    process.stderr.write(`${line}\n`)
  }
})

// A webhook receiver for the tests, never shipped: it answers every POST
// with 200, lists what it got at `GET /requests`, and forgets it at
// `DELETE /requests` (when the worker starts a fresh installation).
const received: { path: string; headers: IncomingHttpHeaders; body: string }[] = []
const receiver = createServer((request, response) => {
  if (request.url === '/requests' && request.method === 'GET') {
    response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(received))

    return
  }

  if (request.url === '/requests' && request.method === 'DELETE') {
    received.length = 0
    response.writeHead(204).end()

    return
  }

  let body = ''
  request.on('data', (chunk: Buffer) => (body += chunk.toString()))
  request.on('end', () => {
    received.push({ path: request.url ?? '', headers: request.headers, body })
    response.writeHead(200, { 'Content-Type': 'text/plain' }).end('received')
  })
})
receiver.listen(Number(receiverPort), '127.0.0.1')

function stop(): void {
  receiver.close()
  server.kill()
  rmSync(root, { recursive: true, force: true })
}

process.on('SIGINT', stop)
process.on('SIGTERM', stop)
server.on('exit', (code) => {
  rmSync(root, { recursive: true, force: true })
  process.exit(code ?? 0)
})
