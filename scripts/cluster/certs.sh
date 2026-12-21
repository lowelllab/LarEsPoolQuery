#!/bin/sh
set -eu

# 签发临时节点证书。CA 私钥只存在于一次性生成容器内，各节点仅挂载自身的私钥。
umask 077
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=ESQB Test CA' \
    -addext 'basicConstraints=critical,CA:TRUE' -keyout /tmp/ca.key -out /ca/ca.crt 2>/dev/null
chmod 644 /ca/ca.crt
for i in 1 2 3; do
    dir="/es$i"
    openssl req -newkey rsa:2048 -nodes -subj "/CN=es$i" -keyout "$dir/node.key" \
        -out /tmp/node.csr 2>/dev/null
    printf 'subjectAltName=DNS:es%s\nextendedKeyUsage=serverAuth,clientAuth\n' "$i" >/tmp/extensions
    openssl x509 -req -in /tmp/node.csr -CA /ca/ca.crt -CAkey /tmp/ca.key -set_serial "$i" \
        -days 1 -extfile /tmp/extensions -out "$dir/node.crt"
    cp /ca/ca.crt "$dir/ca.crt"
    chown 1000:0 "$dir"/*
    chmod 640 "$dir"/*
done
