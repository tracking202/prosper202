// Package protocol is what the control plane and a host say to each other
// (agent/PROTOCOL.md): signed requests, signed jobs and signed licences.
package protocol

import (
	"bytes"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
)

// B64 is the one spelling of bytes on the wire: base64url, no padding, no
// stray trailing bits.
var B64 = base64.RawURLEncoding.Strict()

// Object is a JSON object whose keys are each read once.
type Object struct {
	fields map[string]json.RawMessage
}

// ParseObject refuses a duplicate key, which two readers could take two ways,
// and anything after the object.
func ParseObject(data []byte) (*Object, error) {
	dec := json.NewDecoder(bytes.NewReader(data))
	start, err := dec.Token()
	if err != nil {
		return nil, fmt.Errorf("not JSON: %w", err)
	}
	if start != json.Delim('{') {
		return nil, errors.New("not a JSON object")
	}
	fields := map[string]json.RawMessage{}
	for dec.More() {
		token, err := dec.Token()
		if err != nil {
			return nil, fmt.Errorf("not JSON: %w", err)
		}
		key, ok := token.(string)
		if !ok {
			return nil, errors.New("a key is not a string")
		}
		if _, seen := fields[key]; seen {
			return nil, fmt.Errorf("%q is given twice", key)
		}
		var value json.RawMessage
		if err := dec.Decode(&value); err != nil {
			return nil, fmt.Errorf("not JSON: %w", err)
		}
		fields[key] = value
	}
	if _, err := dec.Token(); err != nil {
		return nil, fmt.Errorf("not JSON: %w", err)
	}
	if _, err := dec.Token(); !errors.Is(err, io.EOF) {
		return nil, errors.New("something follows the object")
	}
	return &Object{fields: fields}, nil
}

func (o *Object) take(key string, into any) error {
	raw, ok := o.fields[key]
	if !ok {
		return fmt.Errorf("%q is missing", key)
	}
	delete(o.fields, key)
	if string(raw) == "null" {
		return fmt.Errorf("%q is null", key)
	}
	if err := json.Unmarshal(raw, into); err != nil {
		return fmt.Errorf("%q has the wrong type", key)
	}
	return nil
}

// String takes a required string.
func (o *Object) String(key string) (string, error) {
	var value string
	err := o.take(key, &value)
	return value, err
}

// Int takes a required whole number.
func (o *Object) Int(key string) (int64, error) {
	var value int64
	err := o.take(key, &value)
	return value, err
}

// Object takes a required object.
func (o *Object) Object(key string) (*Object, error) {
	raw, ok := o.fields[key]
	if !ok {
		return nil, fmt.Errorf("%q is missing", key)
	}
	delete(o.fields, key)
	inner, err := ParseObject(raw)
	if err != nil {
		return nil, fmt.Errorf("%q is %w", key, err)
	}
	return inner, nil
}

// Rest names a key nothing took.
func (o *Object) Rest() error {
	for key := range o.fields {
		return fmt.Errorf("%q is not a known field", key)
	}
	return nil
}
