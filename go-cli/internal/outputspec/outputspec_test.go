package outputspec

import (
	"strings"
	"testing"
)

const doc = `
paths:
  /things:
    parameters: []
    get:
      operationId: listThings
      responses:
        "200":
          content:
            application/json:
              schema:
                type: object
                properties:
                  data:
                    type: array
                    items:
                      allOf:
                        - type: object
                          properties:
                            id: {type: integer, nullable: true, description: "The id. Never 0."}
                            tags:
                              type: array
                              items:
                                type: object
                                properties:
                                  label: {type: string}
                        - $ref: "#/components/schemas/Node"
                  total: {type: integer}
    post:
      operationId: addThing
      responses:
        "201":
          $ref: "#/components/responses/Thing"
  /bare:
    get:
      operationId: bare
      responses:
        "200":
          content:
            application/json:
              schema: {type: object, properties: {data: {type: object, additionalProperties: true}}}
    delete:
      operationId: gone
      responses:
        "204": {description: Gone}
components:
  responses:
    Thing:
      content:
        application/json:
          schema: {type: object, properties: {data: {$ref: "#/components/schemas/Node"}}}
  schemas:
    Node:
      type: object
      properties:
        name: {type: string}
        children:
          type: array
          items: {$ref: "#/components/schemas/Node"}
`

func TestGenerateReadsTheOperationsRows(t *testing.T) {
	src, err := Generate([]byte(doc), []Command{
		{Path: "p202 thing list", Operation: "listThings", Note: "A note.", Add: []Field{{Name: "score", Type: "number"}}},
		{Path: "p202 thing add", Operation: "addThing"},
		{Path: "p202 thing pick", Operation: "listThings", Only: []string{"tags"}, Beside: []string{}},
		{Path: "p202 thing trim", Operation: "listThings", Omit: []string{"tags", "id"}},
	})
	if err != nil {
		t.Fatal(err)
	}
	got := strings.Join(strings.Fields(string(src)), " ")
	for _, want := range []string{
		`"p202 thing list": { Rows: "data[]", Beside: []string{"total"}, Note: "A note.", Fields: []outputField{ ` +
			`{Name: "id", Type: "integer", Nullable: true, Description: "The id"}, {Name: "tags", Type: "array"}, ` +
			`{Name: "tags[].label", Type: "string"}, {Name: "name", Type: "string"}, {Name: "children", Type: "array"}, ` +
			`{Name: "children[].name", Type: "string"}, {Name: "children[].children", Type: "array"}, {Name: "score", Type: "number"}, }, }`,
		`"p202 thing add": { Rows: "data", Fields: []outputField{ {Name: "name", Type: "string"}, {Name: "children", Type: "array"}, }, }`,
		`"p202 thing pick": { Rows: "data[]", Fields: []outputField{ {Name: "tags", Type: "array"}, {Name: "tags[].label", Type: "string"}, }, }`,
		`"p202 thing trim": { Rows: "data[]", Beside: []string{"total"}, Fields: []outputField{ {Name: "name", Type: "string"}, {Name: "children", Type: "array"}, ` +
			`{Name: "children[].name", Type: "string"}, {Name: "children[].children", Type: "array"}, }, }`,
	} {
		if !strings.Contains(got, want) {
			t.Errorf("missing %s\nin %s", want, got)
		}
	}
}

// A map entry the document cannot answer fails the run: an empty or shorter
// list would read as a command that prints nothing.
func TestGenerateRefusesWhatTheDocumentDoesNotSay(t *testing.T) {
	for _, tc := range []struct {
		command Command
		want    string
	}{
		{Command{Operation: "nope"}, "no operation nope"},
		{Command{Operation: "gone"}, "gone has no JSON answer"},
		{Command{Operation: "bare"}, "have no properties"},
		{Command{Operation: "listThings", Only: []string{"id", "colour"}}, "no colour"},
		{Command{Operation: "listThings", Omit: []string{"colour"}}, "no colour"},
		{Command{Operation: "listThings", Beside: []string{"cursor"}}, "no cursor beside its data"},
		{Command{Operation: "listThings", Add: []Field{{Name: "id"}}}, "id is both"},
	} {
		tc.command.Path = "p202 x"
		_, err := Generate([]byte(doc), []Command{tc.command})
		if err == nil || !strings.Contains(err.Error(), tc.want) || !strings.HasPrefix(err.Error(), "p202 x: ") {
			t.Errorf("%+v: want an error naming the command and %q, got %v", tc.command, tc.want, err)
		}
	}
	if _, err := Generate([]byte("paths: [\n"), nil); err == nil {
		t.Error("a document that is not YAML must be refused")
	}
	broken := strings.Replace(doc, `- $ref: "#/components/schemas/Node"`, `- $ref: "#/components/schemas/Nod"`, 1)
	if broken == doc {
		t.Fatal("the reference to break is not in the document")
	}
	if _, err := Generate([]byte(broken), []Command{{Path: "p202 x", Operation: "listThings"}}); err == nil || !strings.Contains(err.Error(), "schemas/Nod names nothing") {
		t.Errorf("a $ref to nothing must be refused, got %v", err)
	}
}
