module aipbx-chat

go 1.25.0

// The chat service is built where it runs, with the distribution's Go: Ubuntu 26.04 ships
// go1.26.8, whose standard library has known vulnerabilities fixed in 1.26.9-1.26.12 (HTTP/2,
// multipart and Range DoS, x509). With GOTOOLCHAIN=auto the go command fetches this release
// (checked against sum.golang.org) when the local one is older, and uses the local one once
// the distribution catches up.
toolchain go1.26.12

require (
	github.com/go-asn1-ber/asn1-ber v1.5.7
	github.com/go-ldap/ldap/v3 v3.4.8
	github.com/go-sql-driver/mysql v1.10.1
	github.com/gorilla/websocket v1.5.3
	golang.org/x/crypto v0.40.0
	golang.org/x/image v0.43.0
)

require (
	filippo.io/edwards25519 v1.2.0 // indirect
	github.com/Azure/go-ntlmssp v0.0.0-20221128193559-754e69321358 // indirect
	github.com/google/uuid v1.6.0 // indirect
	github.com/stretchr/testify v1.9.0 // indirect
	golang.org/x/sys v0.34.0 // indirect
)

godebug multipathtcp=0
