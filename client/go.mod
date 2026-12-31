module informaticasaojose.com.br/sjcyber

go 1.24

require (
	github.com/gosnmp/gosnmp v1.43.2
	github.com/miekg/dns v1.1.63
	golang.org/x/crypto v0.35.0
	golang.org/x/net v0.35.0
	golang.org/x/sys v0.30.0
)

require (
	golang.org/x/mod v0.23.0 // indirect
	golang.org/x/sync v0.11.0 // indirect
	golang.org/x/tools v0.22.0 // indirect
)

replace golang.org/x/crypto => github.com/golang/crypto v0.35.0

replace golang.org/x/sys => github.com/golang/sys v0.30.0

replace github.com/gosnmp/gosnmp => ./terceiros/gosnmp

replace golang.org/x/term => github.com/golang/term v0.29.0

replace golang.org/x/net => github.com/golang/net v0.35.0

replace golang.org/x/text => github.com/golang/text v0.22.0

replace golang.org/x/sync => github.com/golang/sync v0.11.0

replace golang.org/x/tools => github.com/golang/tools v0.30.0

replace golang.org/x/mod => github.com/golang/mod v0.23.0
