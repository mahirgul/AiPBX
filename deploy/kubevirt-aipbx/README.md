# AiPBX migration rehearsal on KubeVirt

This chart runs the supported Ubuntu installation inside a KubeVirt VM.
It uses one persistent boot disk, a pod-network guest interface, and a private
network policy. The release creates no external Service or Ingress. It is a
rehearsal for an existing PBX migration.

## Create a guest

Use an Ubuntu Server 26.04 cloud image approved by your cluster operators. Set
`disk.imageURL` to an immutable image URL, or set `disk.sourcePVC.name` and
`disk.sourcePVC.namespace` for a trusted Ubuntu image PVC. Cross-namespace
cloning requires the VM's service account to have CDI source permissions.
Set `disk.storageClass` to a class supported by CDI and KubeVirt. The default ReadWriteOnce disk prevents compute live migration.
Keep the Helm release and disk until the rehearsal data has been exported or explicitly
discarded.

Create a Secret in the target namespace with a `userdata` key containing NoCloud
cloud-config. Add an SSH public key for the Ubuntu account and disable SSH
password authentication. Keep the private SSH key outside Kubernetes.

```sh
helm upgrade --install aipbx-pilot deploy/kubevirt-aipbx \
  --namespace pbx-test \
  --set cloudInitSecret=aipbx-pilot-cloud-init \
  --set disk.sourcePVC.name=ubuntu-2604 \
  --set runStrategy=Always

kubectl -n pbx-test wait --for=condition=Ready vm/aipbx-pilot --timeout=15m
virtctl -n pbx-test port-forward vm/aipbx-pilot 10022:22 10443:443
```

The default NetworkPolicy denies ingress and allows DNS to the cluster
CoreDNS pods and HTTP(S) to public IPv4 addresses for package installation.
In namespaces with default-deny egress, an HTTP image import also needs a
temporary policy for that VM's CDI importer pod. Scope it to the pilot VM's
unique importer label and allow only DNS and the image download. Remove the
policy after CDI completes. Clusters with a different DNS policy, IPv6-only
package access, or private mirrors need their own guest egress policy. Use the KubeVirt API tunnel for
SSH and HTTPS during the rehearsal.

## Install and verify AiPBX

Copy or clone the reviewed AiPBX release into the guest, check the revision
against the expected commit, and run `sudo bash install.sh` from the local
checkout. Use a rehearsal FQDN with `AIPBX_FQDN`. Retrieve the bootstrap login
from `/root/aipbx-credentials.txt` over the authenticated SSH connection. Run
`sudo aipbx-selftest` and exercise the administrator portal, extension-to-extension
calls, NAT and two-way RTP, voicemail, and a backup restore.

Before connecting a carrier, plan a stable address for SIP and the full RTP
and TURN ranges on a secondary network or through a suitable L4 edge. Restrict
SIP to the carrier and approved clients, configure the addresses AiPBX
advertises to clients, and test media from each network with a spare DID or
separate test trunk. Export and map the 3CX extensions, routes, queues,
recordings and provisioning settings with separate ownership and rollback
plans. Keep carrier routing on 3CX until the cutover is approved.
