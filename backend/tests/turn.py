"""Exercise a running TURN server's peer restrictions without sending peer traffic."""

import argparse
import base64
import hashlib
import hmac
import ipaddress
import os
import secrets
import socket
import struct
import time

COOKIE = 0x2112A442


def attribute(kind, value):
    return struct.pack("!HH", kind, len(value)) + value + b"\0" * (-len(value) % 4)


def request(connection, kind, attributes, key=None):
    transaction = secrets.token_bytes(12)
    body = b"".join(attribute(k, v(transaction) if callable(v) else v) for k, v in attributes)
    header = struct.pack("!HHI", kind, len(body) + (24 if key else 0), COOKIE) + transaction
    if key:
        body += attribute(0x0008, hmac.new(key, header + body, hashlib.sha1).digest())
    connection.send(header + body)
    response = connection.recv(4096)
    response_kind, length, cookie = struct.unpack("!HHI", response[:8])
    assert cookie == COOKIE and response[8:20] == transaction, "Unmatched TURN response"
    values = {}
    offset = 20
    while offset < 20 + length:
        tag, size = struct.unpack("!HH", response[offset:offset + 4])
        values[tag] = response[offset + 4:offset + 4 + size]
        offset += 4 + size + (-size % 4)
    return response_kind, values


def error_code(values):
    value = values.get(0x0009, b"\0\0\0\0")
    return value[2] * 100 + value[3]


def peer_address(address, port):
    ip = ipaddress.ip_address(address)
    def encode(transaction):
        mask = struct.pack("!I", COOKIE) + transaction
        encoded = bytes(a ^ b for a, b in zip(ip.packed, mask))
        return struct.pack("!BBH", 0, 1 if ip.version == 4 else 2, port ^ (COOKIE >> 16)) + encoded
    return encode


def check_family(host, port, username, password, version, denied, allowed):
    with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as connection:
        connection.settimeout(5)
        connection.connect((host, port))
        allocation = [(0x0019, b"\x11\0\0\0")]
        if version == 6:
            allocation.append((0x0017, b"\x02\0\0\0"))
        kind, values = request(connection, 0x0003, allocation)
        assert kind == 0x0113 and error_code(values) == 401, "Expected auth challenge"
        realm, nonce = values[0x0014], values[0x0015]
        key = hashlib.md5(username + b":" + realm + b":" + password).digest()
        auth = [(0x0006, username), (0x0014, realm), (0x0015, nonce)]
        kind, values = request(connection, 0x0003, allocation + auth, key)
        assert kind == 0x0103, f"IPv{version} allocation failed: {error_code(values)}"
        for address in denied:
            kind, values = request(connection, 0x0008, [(0x0012, peer_address(address, 9000))] + auth, key)
            assert kind == 0x0118 and error_code(values) == 403, f"Peer {address} was not denied: {kind:x}, {error_code(values)}"
        kind, values = request(connection, 0x0008, [(0x0012, peer_address(allowed, 9000))] + auth, key)
        assert kind == 0x0108, f"Public IPv{version} peer was denied: {error_code(values)}"
        request(connection, 0x0004, [(0x000D, struct.pack("!I", 0))] + auth, key)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--host", default="127.0.0.1")
    parser.add_argument("--port", type=int, default=3478)
    args = parser.parse_args()
    username = f"{int(time.time()) + 600}:security-test".encode()
    password = base64.b64encode(hmac.new(os.environ["TURN_SECRET"].encode(), username, hashlib.sha1).digest())
    check_family(args.host, args.port, username, password, 4, [
        "0.1.2.3", "10.0.0.1", "100.64.0.1", "100.127.255.254", "127.0.0.1",
        "169.254.169.254", "172.16.0.1", "192.0.0.1", "192.0.2.1", "192.88.99.1",
        "192.168.0.1", "198.18.0.1", "198.51.100.1", "203.0.113.1", "224.0.0.1",
        "240.0.0.1",
    ], "8.8.8.8")
    check_family(args.host, args.port, username, password, 6, [
        "::1", "::ffff:10.0.0.1", "64:ff9b::a00:1", "100::1", "2001::1",
        "2001:db8::1", "2002:a00:1::1", "3fff::1", "fc00::1", "fd00::1",
        "fe80::1", "ff02::1",
    ], "2001:4860:4860::8888")
    print("TURN IPv4/IPv6 peer restriction tests passed (no peer traffic sent).")


if __name__ == "__main__":
    main()
