# Docker

These Docker environments are concrete examples of Relay's [installation instruction](https://relay.so/docs/installation).

## Build images

Run these commands from the repository root. Bake uses the Relay version defined in `docker-bake.hcl` by default:

```bash
BUILD=alpine docker buildx bake --load artifact
```

To build the nightly version:

```bash
BUILD=alpine RELAY=dev docker buildx bake --load artifact
```

To select another distribution:

```bash
BUILD=ubuntu/ubuntu24 docker buildx bake --load artifact
```

The resulting image is tagged `<BUILD>-<RELAY>`. Package examples can be built with `BUILD=apache2 docker buildx bake --load package`; the image is tagged with the package name.
