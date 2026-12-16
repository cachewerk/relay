variable "RELAY" {
  default = "v0.63.0"
}

variable "BUILD" {
  default = "alpine"
}

target "common" {
  context    = "."
  dockerfile = "docker/${BUILD}.Dockerfile"
  pull       = true
}

target "artifact" {
  inherits = ["common"]
  tags     = ["${BUILD}-${RELAY}"]
  args = {
    RELAY = RELAY
  }
}

target "package" {
  inherits = ["common"]
  tags     = [BUILD]
  args = startswith(BUILD, "pie/") ? {
    RELAY = RELAY
  } : {}
}
