"""Round-trip traffic through a disposable Xray Hysteria2 group with certificate pinning."""

from contextlib import ExitStack
from pathlib import Path
import hashlib
import json
import os
import socket
import subprocess
import sys
import tempfile
import time

sys.dont_write_bytecode = True
from vpn_xray_auto_lab import free_port, serve, stop


def main(core, profile_path, assets):
    core, profile_path, assets = (Path(arg).resolve() for arg in (core, profile_path, assets))
    scratch = Path(__file__).resolve().parent / ".tmp"
    with tempfile.TemporaryDirectory(prefix="vpn-hysteria-lab-", dir=scratch) as name, ExitStack() as stack:
        work = Path(name)
        env = {**os.environ, "TMPDIR": name, "TMP": name, "TEMP": name, "XRAY_LOCATION_ASSET": str(assets)}
        logs = []

        def run(args, **kwargs):
            return subprocess.run(args, cwd=work, env=env, capture_output=True, **kwargs)

        def start(label, config):
            path = work / (label + ".json")
            path.write_text(json.dumps(config), encoding="utf-8")
            check = run([core, "run", "-test", "-config", path])
            if check.returncode:
                raise RuntimeError(check.stdout.decode() + check.stderr.decode())
            log = work / (label + ".log")
            logs.append(log)
            stream = stack.enter_context(log.open("w", encoding="utf-8"))
            process = subprocess.Popen([core, "run", "-config", path], cwd=work, env=env, stdout=stream, stderr=subprocess.STDOUT)
            stack.callback(stop, process)
            return process

        run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
             "-subj", "/CN=hy-lab.example", "-keyout", "key.pem", "-out", "cert.pem"], check=True)
        certificate = run(["openssl", "x509", "-in", "cert.pem", "-outform", "DER"], check=True).stdout
        pin = hashlib.sha256(certificate).hexdigest()
        origin = serve(stack, "hysteria-confirmed", 0.02)
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as udp_socket:
            udp_socket.bind(("127.0.0.1", 0))
            udp_port = udp_socket.getsockname()[1]
        profile = json.loads(profile_path.read_text(encoding="utf-8"))
        proxy = next(outbound for outbound in profile["outbounds"] if outbound["protocol"] == "hysteria")
        assert proxy["settings"]["address"] == "hy-lab.example"
        stream = proxy["streamSettings"]
        proxy["settings"]["port"] = udp_port
        stream["tlsSettings"].update(serverName="hy-lab.example", pinnedPeerCertSha256=pin)
        assert stream["sockopt"]["domainStrategy"] == "ForceIP"
        profile["dns"]["hosts"].update({
            "hy-lab.example": "127.0.0.1",
            "hysteria-target.example": "198.51.100.15",
        })
        profile["routing"]["rules"].insert(0, {
            "type": "field", "inboundTag": ["vpn-socks"], "domain": ["full:hysteria-target.example"],
            "balancerTag": profile["routing"]["balancers"][0]["tag"],
        })
        profile["observatory"].update(probeUrl="http://hysteria-target.example/probe", probeInterval="2s")
        profile["inbounds"][0]["port"] = free_port()
        start("server", {
            "log": {"loglevel": "warning"},
            "inbounds": [{
                "port": udp_port, "listen": "127.0.0.1", "protocol": "hysteria",
                "settings": {"version": 2},
                "streamSettings": {
                    "network": "hysteria", "security": "tls",
                    "tlsSettings": {"alpn": ["h3"], "certificates": [{"certificateFile": str(work / "cert.pem"), "keyFile": str(work / "key.pem")}]},
                    "hysteriaSettings": stream["hysteriaSettings"], "finalmask": stream["finalmask"],
                },
            }],
            "outbounds": [{"protocol": "freedom", "settings": {"redirect": f"127.0.0.1:{origin.server_port}",
                "firewall": [{"action": "allow", "network": "tcp", "ip": ["127.0.0.1/32"], "port": origin.server_port}]}}],
        })

        def request(port):
            return run(["curl", "--noproxy", "", "--silent", "--max-time", "2", "--socks5-hostname",
                        f"127.0.0.1:{port}", "http://hysteria-target.example/which"])

        try:
            client = start("client", profile)
            end = time.monotonic() + 16
            while time.monotonic() < end:
                assert client.poll() is None, "Xray client stopped"
                result = request(profile["inbounds"][0]["port"])
                if result.returncode == 0 and result.stdout == b"hysteria-confirmed":
                    break
                time.sleep(0.25)
            else:
                raise AssertionError("The group did not pass traffic through the Hysteria node")
            stream["tlsSettings"]["pinnedPeerCertSha256"] = "0" * 64
            profile["inbounds"][0]["port"] = free_port()
            bad_client = start("bad-pin", profile)
            time.sleep(3)
            assert bad_client.poll() is None and request(profile["inbounds"][0]["port"]).returncode != 0
        except (RuntimeError, AssertionError, subprocess.CalledProcessError):
            for log in logs:
                print(log.name, log.read_text(encoding="utf-8")[-3500:], file=sys.stderr)
            raise
        print("PASS: Hysteria2 traffic through a domain-based RoscomVPN group; incorrect TLS pin blocks traffic.")


if __name__ == "__main__":
    main(*sys.argv[1:])
