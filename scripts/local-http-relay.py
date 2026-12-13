"""Keep idle browser connections away from the single-threaded PHP listener."""

import argparse
import select
import socket
import socketserver


class LocalRelay(socketserver.ThreadingTCPServer):
    daemon_threads = True
    allow_reuse_address = False

    def __init__(self, port, backend_port):
        self.backend = ("127.0.0.1", backend_port)
        super().__init__(("127.0.0.1", port), RelayConnection)


class RelayConnection(socketserver.BaseRequestHandler):
    def handle(self):
        try:
            client = self.request
            client.settimeout(10)
            first_bytes = client.recv(65536)
            if not first_bytes:
                return

            with socket.create_connection(self.server.backend, timeout=10) as backend:
                client.settimeout(310)
                backend.settimeout(310)
                backend.sendall(first_bytes)
                peers = {client: backend, backend: client}
                while peers:
                    ready, _, _ = select.select(list(peers), [], [], 310)
                    if not ready:
                        return
                    for source in ready:
                        data = source.recv(65536)
                        target = peers[source]
                        if data:
                            target.sendall(data)
                        elif source is backend:
                            return
                        else:
                            del peers[source]
                            target.shutdown(socket.SHUT_WR)
        except OSError:
            # A cancelled request or an unused browser connection needs no reply.
            return


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("port", type=int)
    parser.add_argument("backend_port", type=int)
    args = parser.parse_args()
    with LocalRelay(args.port, args.backend_port) as relay:
        relay.serve_forever()
