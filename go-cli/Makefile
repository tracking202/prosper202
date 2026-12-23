BINARY := p202
# 202-config/version.php is the single source of truth; the release build passes
# the same value. A tree without it builds "dev".
VERSION := $(or $(shell sed -n "s/^.version_string = '\([^']*\)';.*/\1/p" ../202-config/version.php 2>/dev/null),dev)
BUILD_DIR := dist

PLATFORMS := linux/amd64 linux/arm64 darwin/amd64 darwin/arm64 windows/amd64 windows/arm64

LDFLAGS := -s -w -X main.version=$(VERSION)

.PHONY: build clean all test

build:
	go build -ldflags "$(LDFLAGS)" -o $(BINARY) .

all: clean
	@mkdir -p $(BUILD_DIR)
	@for platform in $(PLATFORMS); do \
		os=$$(echo $$platform | cut -d/ -f1); \
		arch=$$(echo $$platform | cut -d/ -f2); \
		ext=""; \
		if [ "$$os" = "windows" ]; then ext=".exe"; fi; \
		dir="$(BUILD_DIR)/$$os-$$arch"; \
		mkdir -p $$dir; \
		echo "Building $$dir/$(BINARY)$$ext..."; \
		CGO_ENABLED=0 GOOS=$$os GOARCH=$$arch go build -ldflags "$(LDFLAGS)" -o $$dir/$(BINARY)$$ext . || exit 1; \
	done
	@echo "All builds complete in $(BUILD_DIR)/"

clean:
	rm -rf $(BUILD_DIR) $(BINARY)

test:
	go test ./...
	go vet ./...
