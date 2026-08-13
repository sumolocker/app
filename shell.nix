{pkgs ? import <nixpkgs> {}}: let
  php = pkgs.php83.withExtensions ({
    enabled,
    all,
  }:
    enabled
    ++ [
      all.pdo
      all.pdo_sqlite
      all.sqlite3
      all.mbstring
      all.tokenizer
      all.ctype
      all.curl
      all.fileinfo
      all.openssl
      all.zip
    ]);
in
  pkgs.mkShell {
    packages = [
      php
      php.packages.composer
      pkgs.hledger
      pkgs.nodejs_22
    ];
  }
