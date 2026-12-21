package main

import (
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/gin-gonic/gin"
)

func TestPublicHTTPURL(t *testing.T) {
	if !isPublicHTTPURL("https://example.com/story") {
		t.Fatal("expected https URL to be accepted")
	}
	if isPublicHTTPURL("javascript:alert(1)") {
		t.Fatal("expected javascript URL to be rejected")
	}
	if isPublicHTTPURL("/relative") {
		t.Fatal("expected relative URL to be rejected")
	}
}

func TestHeadlinesRequireInternalToken(t *testing.T) {
	gin.SetMode(gin.TestMode)
	internalToken = "test-token"

	router := gin.New()
	router.GET("/api/v1/headlines/raw", requireInternalToken, func(c *gin.Context) {
		c.Status(http.StatusNoContent)
	})

	missing := httptest.NewRecorder()
	router.ServeHTTP(missing, httptest.NewRequest(http.MethodGet, "/api/v1/headlines/raw", nil))
	if missing.Code != http.StatusUnauthorized {
		t.Fatalf("missing token status %d", missing.Code)
	}

	ok := httptest.NewRecorder()
	request := httptest.NewRequest(http.MethodGet, "/api/v1/headlines/raw", nil)
	request.Header.Set("X-Internal-Token", "test-token")
	router.ServeHTTP(ok, request)
	if ok.Code != http.StatusNoContent {
		t.Fatalf("valid token status %d", ok.Code)
	}
}
