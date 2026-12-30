// Command cmd serves the fake model APIs on 127.0.0.1 for trying the eval by
// hand. --faults lists what goes wrong on which request: 3=429,5=500.
package main

import (
	"flag"
	"fmt"
	"net"
	"net/http"
	"os"
	"strconv"
	"strings"

	"p202modeleval/fakemodel"
)

func main() {
	addr := flag.String("addr", "127.0.0.1:0", "address to listen on")
	key := flag.String("key", "fake-key", "the key it takes")
	faults := flag.String("faults", "", "REQUEST=FAULT, comma-separated")
	write := flag.String("write", "", "arguments of a p202 command that writes, tried once a task, to see it refused")
	flag.Parse()
	at := map[int]fakemodel.Fault{}
	for _, part := range strings.Split(*faults, ",") {
		if part == "" {
			continue
		}
		n, fault, ok := strings.Cut(part, "=")
		i, err := strconv.Atoi(n)
		if !ok || err != nil {
			fmt.Fprintf(os.Stderr, "--faults: %q is not REQUEST=FAULT\n", part)
			os.Exit(2)
		}
		at[i] = fakemodel.Fault(fault)
	}
	server := &fakemodel.Server{Key: *key, Script: func(t fakemodel.Turn) fakemodel.Answer {
		a := fakemodel.Searcher(t)
		if *write != "" && len(t.Results) == 1 {
			a = fakemodel.Answer{Calls: [][]string{strings.Fields(*write)}}
		}
		if f := at[t.N]; f != "" {
			a.Fault = f
		}
		return a
	}}
	listener, err := net.Listen("tcp", *addr)
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	fmt.Printf("READY http://%s\n", listener.Addr())
	fmt.Fprintln(os.Stderr, http.Serve(listener, server))
	os.Exit(1)
}
