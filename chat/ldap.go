package main

// Read-only LDAPv3 phonebook for desk phones (Yealink, Grandstream, Fanvil, Snom...).
// The entries are loaded from MySQL (active non-fax extensions + shared
// phonebook_contacts) with a short bounded cache so bursts of phone queries
// never stampede the database.
//
// Security hardening:
//   - Self-contained sequential per-connection RFC 4511 loop (no concurrent
//     StartTLS/Bind goroutine races).
//   - Iterative bounded BER frame reader (32 KiB max packet, definite length
//     only, depth <= 32, TLV node count <= 256) BEFORE asn1-ber decoding so
//     hostile BER payloads can never exhaust stack or heap memory.
//   - Hard concurrent connection limit (64), per-request read/write deadlines,
//     per-IP bind rate-limiting with bounded state, immediate connection
//     revocation on stop or password rotation, and strict scope/filter checks.

import (
	"context"
	"crypto/subtle"
	"crypto/tls"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/netip"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
	"unicode"

	ber "github.com/go-asn1-ber/asn1-ber"
	"github.com/go-ldap/ldap/v3"
	"github.com/go-sql-driver/mysql"
)

const (
	ldapBaseDN          = "ou=phonebook,dc=aipbx"
	ldapRootDN          = "dc=aipbx"
	ldapBindDN          = "cn=phonebook,dc=aipbx"
	ldapStartTLSOID     = "1.3.6.1.4.1.1466.20037"
	ldapMaxResults      = 500
	ldapMaxFilterLen    = 1024
	ldapMaxFilterDepth  = 16
	ldapMaxFilterNodes  = 128
	ldapMaxBERBytes     = 32 * 1024
	ldapMaxBERDepth     = 32
	ldapMaxBERNodes     = 256
	ldapMaxConns        = 64
	ldapReadTimeout     = 60 * time.Second
	ldapWriteTimeout    = 30 * time.Second
	ldapSearchTimeout   = 5 * time.Second
	ldapEntriesCacheTTL = 10 * time.Second
	ldapBindWindow      = 60 * time.Second
	ldapMaxFailedBinds  = 5
	ldapBindLockout     = 60 * time.Second
	ldapMaxFailureKeys  = 4096
)

func init() {
	ber.MaxPacketLengthBytes = ldapMaxBERBytes
}

// ldapEntry is one person or company contact as a phone sees it.
type ldapEntry struct {
	DN    string
	Attrs map[string][]string // lower-case attribute name -> values
}

// ldapAttrNames gives the spelling phones expect for each attribute.
var ldapAttrNames = map[string]string{
	"objectclass": "objectClass", "cn": "cn", "displayname": "displayName", "givenname": "givenName",
	"sn": "sn", "telephonenumber": "telephoneNumber", "mobile": "mobile", "homephone": "homePhone",
	"mail": "mail", "o": "o", "uid": "uid",
	"namingcontexts": "namingContexts", "supportedldapversion": "supportedLDAPVersion",
	"supportedextension": "supportedExtension",
}

var ldapPhoneAttrs = map[string]bool{"telephonenumber": true, "mobile": true, "homephone": true}

func newLdapEntry(uid, display, first, last, company, work, mobile, other, mail string) ldapEntry {
	display = strings.TrimSpace(display)
	if display == "" {
		display = strings.TrimSpace(first + " " + last)
	}
	if display == "" {
		display = company
	}
	if display == "" {
		display = work
	}
	if last == "" {
		last = display
	}
	a := map[string][]string{
		"objectclass": {"top", "person", "organizationalPerson", "inetOrgPerson"},
		"uid":         {uid},
		"cn":          {display},
		"displayname": {display},
		"sn":          {last},
	}
	for k, v := range map[string]string{"givenname": first, "o": company, "telephonenumber": work, "mobile": mobile, "homephone": other, "mail": mail} {
		if v = strings.TrimSpace(v); v != "" {
			a[k] = []string{v}
		}
	}
	return ldapEntry{DN: "uid=" + ldap.EscapeDN(uid) + "," + ldapBaseDN, Attrs: a}
}

// loadLdapEntries reads the directory: extensions first, then the contacts.
func loadLdapEntries(d *sql.DB) ([]ldapEntry, error) {
	ctx, cancel := context.WithTimeout(context.Background(), ldapSearchTimeout)
	defer cancel()

	var out []ldapEntry
	rows, err := d.QueryContext(ctx, `SELECT extension, full_name, COALESCE(email, '') FROM v_chat_users
		WHERE extension IS NOT NULL AND extension != '' AND is_active = 1
		  AND (extension_type IS NULL OR extension_type != 'fax') ORDER BY extension`)
	if err != nil {
		return nil, err
	}
	for rows.Next() {
		var ext, name, mail string
		if rows.Scan(&ext, &name, &mail) == nil {
			out = append(out, newLdapEntry("ext-"+ext, name, "", "", "", ext, "", "", mail))
		}
	}
	if err := rows.Err(); err != nil {
		_ = rows.Close()
		return nil, err
	}
	_ = rows.Close()

	rows, err = d.QueryContext(ctx, `SELECT id, display_name, first_name, last_name, company, phone_work, phone_mobile, phone_other, email
		FROM phonebook_contacts ORDER BY display_name LIMIT 20000`)
	if err != nil {
		var me *mysql.MySQLError
		if !errors.As(err, &me) || me.Number != 1146 {
			log.Printf("[LDAP] phonebook_contacts query failed: %v", err)
		}
		return out, nil // table not there yet (older schema): extensions only
	}
	defer rows.Close()
	for rows.Next() {
		var id int64
		var f [8]sql.NullString
		if rows.Scan(&id, &f[0], &f[1], &f[2], &f[3], &f[4], &f[5], &f[6], &f[7]) == nil {
			out = append(out, newLdapEntry("c-"+strconv.FormatInt(id, 10), f[0].String, f[1].String, f[2].String,
				f[3].String, f[4].String, f[5].String, f[6].String, f[7].String))
		}
	}
	if err := rows.Err(); err != nil {
		log.Printf("[LDAP] phonebook_contacts rows error: %v", err)
	}
	return out, nil
}

// ---- filters ----

func digitsOnly(s string) string {
	var b strings.Builder
	for _, r := range s {
		if r >= '0' && r <= '9' {
			b.WriteRune(r)
		}
	}
	return b.String()
}

// sameNumber: "+90 532 123 45 67" and "05321234567" are the same number.
func sameNumber(a, b string) bool {
	a, b = digitsOnly(a), digitsOnly(b)
	if a == "" || b == "" {
		return false
	}
	if a == b {
		return true
	}
	if len(a) >= 10 && len(b) >= 10 {
		return a[len(a)-10:] == b[len(b)-10:]
	}
	return false
}

func foldValue(attr, v string) string {
	if ldapPhoneAttrs[attr] {
		return digitsOnly(v)
	}
	return strings.ToLower(strings.TrimSpace(v))
}

func packetString(p *ber.Packet) string {
	if p == nil {
		return ""
	}
	if s, ok := p.Value.(string); ok {
		return s
	}
	if p.Data != nil {
		return p.Data.String()
	}
	return string(p.ByteValue)
}

func packetInt(p *ber.Packet) (int64, bool) {
	if p == nil {
		return 0, false
	}
	switch v := p.Value.(type) {
	case int64:
		return v, true
	case int:
		return int64(v), true
	case uint64:
		return int64(v), true
	}
	if p.Data != nil && p.Data.Len() > 0 && p.Data.Len() <= 8 {
		b := p.Data.Bytes()
		var n int64
		if b[0]&0x80 != 0 {
			n = -1
		}
		for _, c := range b {
			n = (n << 8) | int64(c)
		}
		return n, true
	}
	return 0, false
}

func packetBool(p *ber.Packet) bool {
	if p == nil {
		return false
	}
	if b, ok := p.Value.(bool); ok {
		return b
	}
	if p.Data != nil && p.Data.Len() > 0 {
		return p.Data.Bytes()[0] != 0
	}
	return false
}

// ldapMatch evaluates a compiled filter against an entry.
func ldapMatch(f *ber.Packet, e ldapEntry) bool {
	if f == nil {
		return false
	}
	switch f.Tag {
	case ldap.FilterAnd:
		for _, c := range f.Children {
			if !ldapMatch(c, e) {
				return false
			}
		}
		return true
	case ldap.FilterOr:
		for _, c := range f.Children {
			if ldapMatch(c, e) {
				return true
			}
		}
		return false
	case ldap.FilterNot:
		return len(f.Children) == 1 && !ldapMatch(f.Children[0], e)
	case ldap.FilterPresent:
		return len(e.Attrs[strings.ToLower(packetString(f))]) > 0
	case ldap.FilterEqualityMatch, ldap.FilterApproxMatch, ldap.FilterGreaterOrEqual, ldap.FilterLessOrEqual:
		if len(f.Children) != 2 {
			return false
		}
		attr := strings.ToLower(packetString(f.Children[0]))
		want := packetString(f.Children[1])
		for _, v := range e.Attrs[attr] {
			switch {
			case f.Tag == ldap.FilterGreaterOrEqual && foldValue(attr, v) >= foldValue(attr, want),
				f.Tag == ldap.FilterLessOrEqual && foldValue(attr, v) <= foldValue(attr, want):
				return true
			case f.Tag == ldap.FilterEqualityMatch || f.Tag == ldap.FilterApproxMatch:
				if ldapPhoneAttrs[attr] && sameNumber(v, want) || foldValue(attr, v) == foldValue(attr, want) {
					return true
				}
			}
		}
		return false
	case ldap.FilterSubstrings:
		if len(f.Children) != 2 {
			return false
		}
		attr := strings.ToLower(packetString(f.Children[0]))
		if ldapPhoneAttrs[attr] && !hasDigits(f.Children[1].Children) {
			return false // a name typed into the search is no number
		}
		for _, v := range e.Attrs[attr] {
			if substringMatch(foldValue(attr, v), attr, f.Children[1].Children) {
				return true
			}
		}
		return false
	}
	return false // extensible match and anything unknown
}

func hasDigits(parts []*ber.Packet) bool {
	for _, p := range parts {
		if digitsOnly(packetString(p)) != "" {
			return true
		}
	}
	return false
}

func substringMatch(v, attr string, parts []*ber.Packet) bool {
	pos := 0
	for _, p := range parts {
		s := foldValue(attr, packetString(p))
		if s == "" {
			continue
		}
		switch p.Tag {
		case ldap.FilterSubstringsInitial:
			if !strings.HasPrefix(v, s) {
				return false
			}
			pos = len(s)
		case ldap.FilterSubstringsAny:
			i := strings.Index(v[pos:], s)
			if i < 0 {
				return false
			}
			pos += i + len(s)
		case ldap.FilterSubstringsFinal:
			if len(v)-len(s) < pos || !strings.HasSuffix(v, s) {
				return false
			}
		}
	}
	return true
}

// inScope: the entries are all one level below ldapBaseDN.
func inScope(base string, scope int) bool {
	b := strings.ToLower(strings.ReplaceAll(strings.TrimSpace(base), " ", ""))
	switch b {
	case ldapBaseDN:
		return scope == ldap.ScopeSingleLevel || scope == ldap.ScopeWholeSubtree
	case ldapRootDN, "":
		return scope == ldap.ScopeWholeSubtree
	}
	return false
}

func isHexChar(c byte) bool {
	return (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F')
}

func validLdapFilter(filter string) bool {
	if filter == "" || len(filter) > ldapMaxFilterLen {
		return false
	}
	depth := 0
	for i := 0; i < len(filter); i++ {
		switch filter[i] {
		case '\\':
			if i+2 >= len(filter) || !isHexChar(filter[i+1]) || !isHexChar(filter[i+2]) {
				return false
			}
			i += 2
		case '(':
			depth++
			if depth > ldapMaxFilterDepth {
				return false
			}
		case ')':
			depth--
			if depth < 0 {
				return false
			}
		}
	}
	return depth == 0
}

// validateFilterPacket verifies depth and total node count iteratively on the
// decoded BER filter tree before decompilation/evaluation.
func validateFilterPacket(root *ber.Packet) bool {
	if root == nil {
		return false
	}
	type frame struct {
		p     *ber.Packet
		depth int
	}
	stack := []frame{{p: root, depth: 1}}
	nodes := 0
	for len(stack) > 0 {
		cur := stack[len(stack)-1]
		stack = stack[:len(stack)-1]
		if cur.p == nil || cur.depth > ldapMaxFilterDepth {
			return false
		}
		nodes++
		if nodes > ldapMaxFilterNodes {
			return false
		}
		switch cur.p.Tag {
		case ldap.FilterAnd, ldap.FilterOr, ldap.FilterNot:
			for _, c := range cur.p.Children {
				stack = append(stack, frame{p: c, depth: cur.depth + 1})
			}
		}
	}
	return true
}

// ---- bounded iterative BER reader (F-01 defense) ----

var errMalformedBER = errors.New("malformed or oversized BER packet")

// readBERHeader reads one BER tag+definite-length header from r without
// over-reading past the header bytes.
func readBERHeader(r io.Reader) (header []byte, contentLen int, constructed bool, err error) {
	var b [1]byte
	if _, err = io.ReadFull(r, b[:]); err != nil {
		return nil, 0, false, err
	}
	tag0 := b[0]
	constructed = (tag0 & 0x20) != 0
	header = append(header, tag0)
	if (tag0 & 0x1f) == 0x1f {
		// High-tag-number form: bounded to at most 4 continuation octets.
		for i := 0; i < 4; i++ {
			if _, err = io.ReadFull(r, b[:]); err != nil {
				return nil, 0, false, err
			}
			header = append(header, b[0])
			if (b[0] & 0x80) == 0 {
				break
			}
			if i == 3 {
				return nil, 0, false, errMalformedBER
			}
		}
	}
	if _, err = io.ReadFull(r, b[:]); err != nil {
		return nil, 0, false, err
	}
	lenByte := b[0]
	header = append(header, lenByte)
	if lenByte == 0x80 {
		// Indefinite length is forbidden by RFC 4511 §5.1 and abused for DoS.
		return nil, 0, false, errMalformedBER
	}
	if (lenByte & 0x80) == 0 {
		return header, int(lenByte), constructed, nil
	}
	numOctets := int(lenByte & 0x7f)
	if numOctets == 0 || numOctets > 4 {
		return nil, 0, false, errMalformedBER
	}
	lenBuf := make([]byte, numOctets)
	if _, err = io.ReadFull(r, lenBuf); err != nil {
		return nil, 0, false, err
	}
	header = append(header, lenBuf...)
	n := 0
	for _, oct := range lenBuf {
		n = (n << 8) | int(oct)
		if n > ldapMaxBERBytes {
			return nil, 0, false, errMalformedBER
		}
	}
	return header, n, constructed, nil
}

// validateBERStructure walks a complete BER packet iteratively (zero recursion)
// enforcing definite lengths, nesting depth <= maxDepth, and node count <= maxNodes.
func validateBERStructure(raw []byte, maxDepth, maxNodes int) error {
	type scope struct {
		pos int
		end int
	}
	stack := []scope{{pos: 0, end: len(raw)}}
	nodes := 0
	for len(stack) > 0 {
		top := &stack[len(stack)-1]
		if top.pos == top.end {
			stack = stack[:len(stack)-1]
			continue
		}
		if top.pos > top.end {
			return errMalformedBER
		}
		nodes++
		if nodes > maxNodes {
			return errMalformedBER
		}
		p := top.pos
		tag0 := raw[p]
		constructed := (tag0 & 0x20) != 0
		p++
		if (tag0 & 0x1f) == 0x1f {
			count := 0
			for {
				if p >= top.end || count >= 4 {
					return errMalformedBER
				}
				c := raw[p]
				p++
				count++
				if (c & 0x80) == 0 {
					break
				}
			}
		}
		if p >= top.end {
			return errMalformedBER
		}
		lenByte := raw[p]
		p++
		if lenByte == 0x80 {
			return errMalformedBER
		}
		var length int
		if (lenByte & 0x80) == 0 {
			length = int(lenByte)
		} else {
			numOctets := int(lenByte & 0x7f)
			if numOctets == 0 || numOctets > 4 || p+numOctets > top.end {
				return errMalformedBER
			}
			for i := 0; i < numOctets; i++ {
				length = (length << 8) | int(raw[p+i])
				if length > top.end-p {
					return errMalformedBER
				}
			}
			p += numOctets
		}
		valEnd := p + length
		if valEnd > top.end || valEnd < p {
			return errMalformedBER
		}
		top.pos = valEnd
		if constructed {
			if len(stack) >= maxDepth {
				return errMalformedBER
			}
			stack = append(stack, scope{pos: p, end: valEnd})
		}
	}
	return nil
}

// readBoundedBERPacket reads one complete LDAP BER message from r enforcing
// size, depth, definite-length, and node limits BEFORE calling ber.DecodePacketErr.
func readBoundedBERPacket(r io.Reader) (*ber.Packet, error) {
	hdr, contentLen, constructed, err := readBERHeader(r)
	if err != nil {
		return nil, err
	}
	if !constructed || len(hdr)+contentLen > ldapMaxBERBytes {
		return nil, errMalformedBER
	}
	raw := make([]byte, len(hdr)+contentLen)
	copy(raw, hdr)
	if contentLen > 0 {
		if _, err := io.ReadFull(r, raw[len(hdr):]); err != nil {
			return nil, err
		}
	}
	if err := validateBERStructure(raw, ldapMaxBERDepth, ldapMaxBERNodes); err != nil {
		return nil, err
	}
	return ber.DecodePacketErr(raw)
}

// ---- LDAP response encoders ----

func encodeLdapResult(msgID int64, appCode int, resultCode uint16, diagMsg, responseName string) []byte {
	env := ber.Encode(ber.ClassUniversal, ber.TypeConstructed, ber.TagSequence, nil, "LDAP Message")
	env.AppendChild(ber.NewInteger(ber.ClassUniversal, ber.TypePrimitive, ber.TagInteger, msgID, "MessageID"))
	op := ber.Encode(ber.ClassApplication, ber.TypeConstructed, ber.Tag(appCode), nil, "LDAPResult")
	op.AppendChild(ber.NewInteger(ber.ClassUniversal, ber.TypePrimitive, ber.TagEnumerated, int64(resultCode), "resultCode"))
	op.AppendChild(ber.NewString(ber.ClassUniversal, ber.TypePrimitive, ber.TagOctetString, "", "matchedDN"))
	op.AppendChild(ber.NewString(ber.ClassUniversal, ber.TypePrimitive, ber.TagOctetString, diagMsg, "diagnosticMessage"))
	if responseName != "" {
		op.AppendChild(ber.NewString(ber.ClassContext, ber.TypePrimitive, ber.Tag(10), responseName, "responseName"))
	}
	env.AppendChild(op)
	return env.Bytes()
}

func encodeSearchEntry(msgID int64, e ldapEntry, requested []string, typesOnly bool) []byte {
	env := ber.Encode(ber.ClassUniversal, ber.TypeConstructed, ber.TagSequence, nil, "LDAP Message")
	env.AppendChild(ber.NewInteger(ber.ClassUniversal, ber.TypePrimitive, ber.TagInteger, msgID, "MessageID"))
	op := ber.Encode(ber.ClassApplication, ber.TypeConstructed, ber.Tag(ldap.ApplicationSearchResultEntry), nil, "SearchResultEntry")
	op.AppendChild(ber.NewString(ber.ClassUniversal, ber.TypePrimitive, ber.TagOctetString, e.DN, "objectName"))
	attrsPkt := ber.Encode(ber.ClassUniversal, ber.TypeConstructed, ber.TagSequence, nil, "attributes")

	keys := make([]string, 0, len(e.Attrs))
	for attr := range e.Attrs {
		if wantAttr(requested, attr) {
			keys = append(keys, attr)
		}
	}
	sort.Strings(keys)
	for _, attr := range keys {
		attrName := ldapAttrNames[attr]
		if attrName == "" {
			attrName = attr
		}
		pa := ber.Encode(ber.ClassUniversal, ber.TypeConstructed, ber.TagSequence, nil, "PartialAttribute")
		pa.AppendChild(ber.NewString(ber.ClassUniversal, ber.TypePrimitive, ber.TagOctetString, attrName, "type"))
		valSet := ber.Encode(ber.ClassUniversal, ber.TypeConstructed, ber.TagSet, nil, "vals")
		if !typesOnly {
			for _, v := range e.Attrs[attr] {
				valSet.AppendChild(ber.NewString(ber.ClassUniversal, ber.TypePrimitive, ber.TagOctetString, v, "val"))
			}
		}
		pa.AppendChild(valSet)
		attrsPkt.AppendChild(pa)
	}
	op.AppendChild(attrsPkt)
	env.AppendChild(op)
	return env.Bytes()
}

func writeAllWithDeadline(conn net.Conn, data []byte) error {
	_ = conn.SetWriteDeadline(time.Now().Add(ldapWriteTimeout))
	_, err := conn.Write(data)
	return err
}

// ---- server ----

type ldapSettings struct {
	Enabled   bool
	Password  string
	Anonymous bool
	// The phone networks of Phone provisioning (provision_allowed_networks); see clientAllowed.
	Networks              []netip.Prefix
	HasConfiguredNetworks bool
}

func ldapNetworksEqual(a, b ldapSettings) bool {
	if a.HasConfiguredNetworks != b.HasConfiguredNetworks || len(a.Networks) != len(b.Networks) {
		return false
	}
	for i := range a.Networks {
		if a.Networks[i] != b.Networks[i] {
			return false
		}
	}
	return true
}

// parseLdapNetworks reads provision_allowed_networks as PhoneProvisionService::parseNetworks()
// does: CIDRs or single addresses, separated by spaces, commas or new lines; invalid entries
// are skipped.
func parseLdapNetworks(text string) []netip.Prefix {
	var out []netip.Prefix
	for _, entry := range strings.FieldsFunc(text, func(r rune) bool { return r == ',' || unicode.IsSpace(r) }) {
		if p, err := netip.ParsePrefix(entry); err == nil {
			out = append(out, p.Masked())
		} else if a, err := netip.ParseAddr(entry); err == nil {
			out = append(out, netip.PrefixFrom(a.Unmap(), a.Unmap().BitLen()))
		}
	}
	return out
}

// clientAllowed says who may talk to the phonebook. This host always may. With phone
// networks set in Phone provisioning only those may; without, only private, CGNAT, ULA and
// link-local addresses: the phonebook password never crosses the internet in clear (389)
// and the directory is not readable from outside even when port 389 is open.
func clientAllowed(s ldapSettings, ip netip.Addr) bool {
	ip = ip.Unmap()
	if !ip.IsValid() {
		return false
	}
	if ip.IsLoopback() {
		return true
	}
	if s.HasConfiguredNetworks {
		for _, p := range s.Networks {
			if p.Contains(ip) {
				return true
			}
		}
		return false
	}
	if len(s.Networks) > 0 {
		for _, p := range s.Networks {
			if p.Contains(ip) {
				return true
			}
		}
		return false
	}
	return ip.IsPrivate() || ip.IsLinkLocalUnicast() || netip.MustParsePrefix("100.64.0.0/10").Contains(ip)
}

func loadLdapSettings(d *sql.DB, envKey string) ldapSettings {
	s := ldapSettings{}
	ctx, cancel := context.WithTimeout(context.Background(), ldapSearchTimeout)
	defer cancel()
	rows, err := d.QueryContext(ctx, `SELECT setting_key, setting_value FROM v_chat_settings WHERE setting_key IN
		('ldap_server_enabled', 'ldap_server_password', 'ldap_server_anonymous', 'provision_allowed_networks')`)
	if err != nil {
		return s
	}
	defer rows.Close()
	for rows.Next() {
		var k, v string
		if rows.Scan(&k, &v) != nil {
			continue
		}
		switch k {
		case "ldap_server_enabled":
			s.Enabled = v == "1"
		case "ldap_server_anonymous":
			s.Anonymous = v == "1"
		case "ldap_server_password":
			s.Password = openSecretWithContext(v, "sys_settings:ldap_server_password", settingsKey(envKey))
		case "provision_allowed_networks":
			s.HasConfiguredNetworks = strings.TrimSpace(v) != ""
			s.Networks = parseLdapNetworks(v)
		}
	}
	return s
}

// bindAllowed: the phonebook user with the right password, or nobody at all
// when anonymous reading is on.
func bindAllowed(s ldapSettings, dn, password string) bool {
	user := strings.ToLower(strings.ReplaceAll(strings.TrimSpace(dn), " ", ""))
	if user == "" && password == "" {
		return s.Anonymous
	}
	if user != ldapBindDN && user != "phonebook" && user != "cn=phonebook" {
		return false
	}
	return s.Password != "" && subtle.ConstantTimeCompare([]byte(password), []byte(s.Password)) == 1
}

type ldapBindFailureState struct {
	failures     int
	windowStart  time.Time
	blockedUntil time.Time
}

type LdapDirectory struct {
	load         func() ([]ldapEntry, error) // the directory as it is now
	envKey       string
	mu           sync.Mutex
	settings     ldapSettings
	authGen      uint64
	stopped      bool
	bound        map[string]bool                 // retained for compatibility & observability
	bindFailures map[string]ldapBindFailureState // "<listener>:<client-ip>" -> failed bind tracking
	listeners    []net.Listener
	conns        map[net.Conn]struct{}
	connSem      chan struct{}
	wg           sync.WaitGroup

	cacheMu      sync.Mutex
	cached       []ldapEntry
	cachedAt     time.Time
	cacheRefresh bool
}

func (l *LdapDirectory) ensureInitLocked() {
	if l.bound == nil {
		l.bound = map[string]bool{}
	}
	if l.bindFailures == nil {
		l.bindFailures = map[string]ldapBindFailureState{}
	}
	if l.conns == nil {
		l.conns = map[net.Conn]struct{}{}
	}
	if l.connSem == nil {
		l.connSem = make(chan struct{}, ldapMaxConns)
	}
}

func (l *LdapDirectory) currentWithGen() (ldapSettings, uint64, bool) {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.settings, l.authGen, !l.stopped
}

func (l *LdapDirectory) invalidateAuthLocked() {
	l.authGen++
	l.bound = map[string]bool{}
}

func (l *LdapDirectory) invalidateAuth() {
	l.mu.Lock()
	l.invalidateAuthLocked()
	l.mu.Unlock()
}

func (l *LdapDirectory) loadEntriesCached() ([]ldapEntry, error) {
	l.cacheMu.Lock()
	if l.cached != nil && time.Since(l.cachedAt) < ldapEntriesCacheTTL {
		out := l.cached
		l.cacheMu.Unlock()
		return out, nil
	}
	loader := l.load
	if loader == nil {
		l.cacheMu.Unlock()
		return nil, errors.New("directory loader unavailable")
	}
	entries, err := loader()
	if err != nil {
		// On transient DB error, keep stale snapshot only if none is unavailable.
		l.cacheMu.Unlock()
		return nil, err
	}
	l.cached = entries
	l.cachedAt = time.Now()
	l.cacheMu.Unlock()
	return entries, nil
}

func remoteIPKey(addr net.Addr) string {
	if addr == nil {
		return "unknown"
	}
	host, _, err := net.SplitHostPort(addr.String())
	if err != nil {
		host = addr.String()
	}
	if ip, err := netip.ParseAddr(host); err == nil {
		return ip.Unmap().String()
	}
	return host
}

func (l *LdapDirectory) isRateLimited(rateKey string, now time.Time) bool {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.ensureInitLocked()
	st := l.bindFailures[rateKey]
	return !st.blockedUntil.IsZero() && now.Before(st.blockedUntil)
}

func (l *LdapDirectory) clearFailedBinds(rateKey string) {
	l.mu.Lock()
	l.ensureInitLocked()
	delete(l.bindFailures, rateKey)
	l.mu.Unlock()
}

func (l *LdapDirectory) recordFailedBind(rateKey string, now time.Time) {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.ensureInitLocked()
	if len(l.bindFailures) >= ldapMaxFailureKeys {
		for k, v := range l.bindFailures {
			if (!v.blockedUntil.IsZero() && now.After(v.blockedUntil)) ||
				(v.blockedUntil.IsZero() && now.Sub(v.windowStart) > ldapBindWindow) {
				delete(l.bindFailures, k)
			}
		}
		// Hard cap eviction if still full (e.g. distributed IP flood).
		if len(l.bindFailures) >= ldapMaxFailureKeys {
			var oldestKey string
			var oldestTime time.Time
			for k, v := range l.bindFailures {
				if oldestKey == "" || v.windowStart.Before(oldestTime) {
					oldestKey = k
					oldestTime = v.windowStart
				}
			}
			if oldestKey != "" {
				delete(l.bindFailures, oldestKey)
			}
		}
	}
	st := l.bindFailures[rateKey]
	if st.windowStart.IsZero() || now.Sub(st.windowStart) > ldapBindWindow {
		st.failures = 0
		st.windowStart = now
		st.blockedUntil = time.Time{}
	}
	st.failures++
	if st.failures >= ldapMaxFailedBinds {
		st.blockedUntil = now.Add(ldapBindLockout)
	}
	l.bindFailures[rateKey] = st
}

func (l *LdapDirectory) trackConn(c net.Conn) bool {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.ensureInitLocked()
	if l.stopped {
		return false
	}
	l.conns[c] = struct{}{}
	return true
}

func (l *LdapDirectory) untrackConn(c net.Conn, connKey string) {
	l.mu.Lock()
	delete(l.conns, c)
	delete(l.bound, connKey)
	l.mu.Unlock()
}

func (l *LdapDirectory) handleConn(conn net.Conn, listenerName string, startTLSCfg *tls.Config, isTLS bool) {
	remoteIP := remoteIPKey(conn.RemoteAddr())
	rateKey := listenerName + ":" + remoteIP
	connKey := fmt.Sprintf("%s:%p", listenerName, conn)

	defer func() {
		l.untrackConn(conn, connKey)
		_ = conn.Close()
		<-l.connSem
	}()

	// Clients outside the phone networks are closed before reading anything (see clientAllowed).
	if addr, err := netip.ParseAddr(remoteIP); err != nil {
		return
	} else if settings, _, _ := l.currentWithGen(); !clientAllowed(settings, addr) {
		return
	}

	connTLS := isTLS
	bound := false
	var boundGen uint64

	for {
		_ = conn.SetReadDeadline(time.Now().Add(ldapReadTimeout))
		pkt, err := readBoundedBERPacket(conn)
		if err != nil {
			return
		}
		if len(pkt.Children) < 2 {
			return
		}
		msgID, ok := packetInt(pkt.Children[0])
		if !ok || msgID < 0 {
			return
		}
		op := pkt.Children[1]
		if op.ClassType != ber.ClassApplication {
			return
		}

		switch int(op.Tag) {
		case ldap.ApplicationUnbindRequest:
			return

		case ldap.ApplicationAbandonRequest:
			continue

		case ldap.ApplicationBindRequest:
			bound = false
			l.mu.Lock()
			delete(l.bound, connKey)
			l.mu.Unlock()

			now := time.Now()
			if l.isRateLimited(rateKey, now) {
				log.Printf("[LDAP] bind rate-limited for %s", rateKey)
				if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationBindResponse, ldap.LDAPResultBusy, "", "")) != nil {
					return
				}
				continue
			}
			settings, gen, active := l.currentWithGen()
			if !active || !settings.Enabled {
				if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationBindResponse, ldap.LDAPResultUnavailable, "", "")) != nil {
					return
				}
				continue
			}
			if ldapRequireTLS() && !connTLS {
				if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationBindResponse, ldap.LDAPResultConfidentialityRequired, "", "")) != nil {
					return
				}
				continue
			}

			var resultCode uint16 = ldap.LDAPResultInvalidCredentials
			if len(op.Children) >= 3 && op.Children[2].ClassType == ber.ClassContext && op.Children[2].Tag == 0 {
				dn := packetString(op.Children[1])
				pw := packetString(op.Children[2])
				if bindAllowed(settings, dn, pw) {
					bound = true
					boundGen = gen
					l.mu.Lock()
					l.ensureInitLocked()
					l.bound[connKey] = true
					l.mu.Unlock()
					l.clearFailedBinds(rateKey)
					resultCode = ldap.LDAPResultSuccess
				} else {
					l.recordFailedBind(rateKey, now)
					log.Printf("[LDAP] failed bind for %q from %s", dn, rateKey)
				}
			} else {
				l.recordFailedBind(rateKey, now)
				resultCode = ldap.LDAPResultAuthMethodNotSupported
				log.Printf("[LDAP] unsupported bind auth method from %s", rateKey)
			}
			if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationBindResponse, resultCode, "", "")) != nil {
				return
			}

		case ldap.ApplicationExtendedRequest:
			reqOID := ""
			if len(op.Children) >= 1 {
				reqOID = packetString(op.Children[0])
			}
			if reqOID != ldapStartTLSOID {
				if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationExtendedResponse, ldap.LDAPResultProtocolError, "", "")) != nil {
					return
				}
				continue
			}
			// RFC 4511 §4.14: StartTLS is only valid on a non-TLS connection when a cert is available.
			if connTLS || startTLSCfg == nil {
				if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationExtendedResponse, ldap.LDAPResultOperationsError, "", ldapStartTLSOID)) != nil {
					return
				}
				continue
			}
			// Reset prior auth strictly before sending StartTLS success.
			bound = false
			l.mu.Lock()
			delete(l.bound, connKey)
			l.mu.Unlock()
			if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationExtendedResponse, ldap.LDAPResultSuccess, "", ldapStartTLSOID)) != nil {
				return
			}
			tlsConn := tls.Server(conn, startTLSCfg)
			hsCtx, hsCancel := context.WithTimeout(context.Background(), 15*time.Second)
			hsErr := tlsConn.HandshakeContext(hsCtx)
			hsCancel()
			if hsErr != nil {
				log.Printf("[LDAP] StartTLS handshake failed from %s: %v", rateKey, hsErr)
				return // close connection immediately; never resume plaintext
			}
			// Replace tracked connection handle so stop() can also close the upgraded wrapper.
			l.mu.Lock()
			delete(l.conns, conn)
			if l.stopped {
				l.mu.Unlock()
				_ = tlsConn.Close()
				return
			}
			l.conns[tlsConn] = struct{}{}
			l.mu.Unlock()
			conn = tlsConn
			connTLS = true

		case ldap.ApplicationSearchRequest:
			if !l.handleSearch(conn, msgID, op, startTLSCfg != nil && !connTLS, connTLS, &bound, boundGen) {
				return
			}

		case ldap.ApplicationAddRequest:
			if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationAddResponse, ldap.LDAPResultUnwillingToPerform, "", "")) != nil {
				return
			}
		case ldap.ApplicationModifyRequest:
			if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationModifyResponse, ldap.LDAPResultUnwillingToPerform, "", "")) != nil {
				return
			}
		case ldap.ApplicationDelRequest:
			if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationDelResponse, ldap.LDAPResultUnwillingToPerform, "", "")) != nil {
				return
			}
		case ldap.ApplicationModifyDNRequest:
			if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationModifyDNResponse, ldap.LDAPResultUnwillingToPerform, "", "")) != nil {
				return
			}
		case ldap.ApplicationCompareRequest:
			if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationCompareResponse, ldap.LDAPResultUnwillingToPerform, "", "")) != nil {
				return
			}
		default:
			if writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationExtendedResponse, ldap.LDAPResultUnwillingToPerform, "", "")) != nil {
				return
			}
		}
	}
}

func (l *LdapDirectory) handleSearch(conn net.Conn, msgID int64, op *ber.Packet, advertiseStartTLS, connTLS bool, bound *bool, boundGen uint64) bool {
	sendDone := func(code uint16) bool {
		return writeAllWithDeadline(conn, encodeLdapResult(msgID, ldap.ApplicationSearchResultDone, code, "", "")) == nil
	}
	if len(op.Children) < 8 {
		return sendDone(ldap.LDAPResultProtocolError)
	}
	baseDN := packetString(op.Children[0])
	scope64, okScope := packetInt(op.Children[1])
	sizeLimit64, _ := packetInt(op.Children[3])
	timeLimit64, _ := packetInt(op.Children[4])
	typesOnly := packetBool(op.Children[5])
	filterPkt := op.Children[6]
	attrsPkt := op.Children[7]
	if !okScope || !validateFilterPacket(filterPkt) {
		return sendDone(ldap.LDAPResultProtocolError)
	}
	filterStr, err := ldap.DecompileFilter(filterPkt)
	if err != nil || !validLdapFilter(filterStr) {
		return sendDone(ldap.LDAPResultProtocolError)
	}
	var reqAttrs []string
	if attrsPkt != nil {
		for _, a := range attrsPkt.Children {
			reqAttrs = append(reqAttrs, packetString(a))
		}
	}

	settings, gen, active := l.currentWithGen()
	if !active || !settings.Enabled {
		return sendDone(ldap.LDAPResultUnavailable)
	}
	if *bound && boundGen != gen {
		*bound = false
	}

	// RootDSE discovery (RFC 4512 §5.1).
	if strings.TrimSpace(baseDN) == "" && int(scope64) == ldap.ScopeBaseObject {
		rootAttrs := map[string][]string{
			"objectclass":          {"top"},
			"namingcontexts":       {ldapBaseDN},
			"supportedldapversion": {"3"},
		}
		if advertiseStartTLS {
			rootAttrs["supportedextension"] = []string{ldapStartTLSOID}
		}
		rootDSE := ldapEntry{DN: "", Attrs: rootAttrs}
		if ldapMatch(filterPkt, rootDSE) {
			if writeAllWithDeadline(conn, encodeSearchEntry(msgID, rootDSE, reqAttrs, typesOnly)) != nil {
				return false
			}
		}
		return sendDone(ldap.LDAPResultSuccess)
	}

	if ldapRequireTLS() && !connTLS {
		return sendDone(ldap.LDAPResultConfidentialityRequired)
	}
	if !(*bound || settings.Anonymous) {
		return sendDone(ldap.LDAPResultInsufficientAccessRights)
	}
	if !inScope(baseDN, int(scope64)) {
		return sendDone(ldap.LDAPResultNoSuchObject)
	}

	entries, err := l.loadEntriesCached()
	if err != nil {
		return sendDone(ldap.LDAPResultUnavailable)
	}

	limit := ldapMaxResults
	if sizeLimit64 > 0 && int(sizeLimit64) < limit {
		limit = int(sizeLimit64)
	}
	maxDur := ldapSearchTimeout
	if timeLimit64 > 0 && time.Duration(timeLimit64)*time.Second < maxDur {
		maxDur = time.Duration(timeLimit64) * time.Second
	}
	deadline := time.Now().Add(maxDur)

	sent := 0
	for i, e := range entries {
		if i&63 == 63 && time.Now().After(deadline) {
			return sendDone(ldap.LDAPResultTimeLimitExceeded)
		}
		if !ldapMatch(filterPkt, e) {
			continue
		}
		if sent >= limit {
			return sendDone(ldap.LDAPResultSizeLimitExceeded)
		}
		if writeAllWithDeadline(conn, encodeSearchEntry(msgID, e, reqAttrs, typesOnly)) != nil {
			return false
		}
		sent++
	}
	return sendDone(ldap.LDAPResultSuccess)
}

func wantAttr(requested []string, attr string) bool {
	if len(requested) == 0 {
		return true
	}
	for _, a := range requested {
		if a == "*" || strings.EqualFold(a, attr) {
			return true
		}
	}
	return false
}

// ldapTLS: the portal certificate, handed over by systemd (LoadCredential),
// so the service user never reads the key file itself.
func ldapTLS() *tls.Config {
	dir := os.Getenv("CREDENTIALS_DIRECTORY")
	if dir == "" {
		return nil
	}
	cert, err := tls.LoadX509KeyPair(filepath.Join(dir, "ldap.crt"), filepath.Join(dir, "ldap.key"))
	if err != nil {
		return nil
	}
	return &tls.Config{Certificates: []tls.Certificate{cert}, MinVersion: tls.VersionTLS12}
}

func envPort(name, def string) string {
	v := strings.TrimSpace(os.Getenv(name))
	if v == "" || strings.IndexFunc(v, func(r rune) bool { return !unicode.IsDigit(r) }) >= 0 {
		return def
	}
	n, err := strconv.Atoi(v)
	if err != nil || n < 1 || n > 65535 {
		return def
	}
	return v
}

func ldapRequireTLS() bool {
	v := strings.TrimSpace(os.Getenv("LDAP_REQUIRE_TLS"))
	return v == "1" || strings.EqualFold(v, "true") || strings.EqualFold(v, "yes")
}

func ldapBindHost() string {
	return strings.Trim(strings.TrimSpace(os.Getenv("LDAP_BIND_HOST")), "[]")
}

func (l *LdapDirectory) acceptLoop(ln net.Listener, name string, startTLSCfg *tls.Config, isTLS bool) {
	defer l.wg.Done()
	for {
		conn, err := ln.Accept()
		if err != nil {
			if errors.Is(err, net.ErrClosed) {
				return
			}
			l.mu.Lock()
			stopped := l.stopped
			l.mu.Unlock()
			if stopped {
				return
			}
			log.Printf("[LDAP] %s accept error: %v", name, err)
			time.Sleep(50 * time.Millisecond)
			continue
		}
		select {
		case l.connSem <- struct{}{}:
		default:
			_ = conn.Close()
			continue
		}
		if !l.trackConn(conn) {
			_ = conn.Close()
			<-l.connSem
			return
		}
		l.wg.Add(1)
		goSafe("ldap.conn."+name, func() {
			defer l.wg.Done()
			l.handleConn(conn, name, startTLSCfg, isTLS)
		})
	}
}

func (l *LdapDirectory) start() {
	l.mu.Lock()
	l.ensureInitLocked()
	l.stopped = false
	l.mu.Unlock()

	tlsCfg := ldapTLS()
	bindHost := ldapBindHost()
	specs := []struct {
		name, addr string
		tls        bool
	}{{"ldap", net.JoinHostPort(bindHost, envPort("LDAP_PORT", "389")), false}}
	if tlsCfg != nil {
		specs = append(specs, struct {
			name, addr string
			tls        bool
		}{"ldaps", net.JoinHostPort(bindHost, envPort("LDAPS_PORT", "636")), true})
	}
	for _, spec := range specs {
		var (
			ln  net.Listener
			err error
		)
		if spec.tls {
			ln, err = tls.Listen("tcp", spec.addr, tlsCfg)
		} else {
			ln, err = net.Listen("tcp", spec.addr)
		}
		if err != nil {
			log.Printf("[LDAP] %s listen on %s failed: %v", spec.name, spec.addr, err)
			continue
		}
		startTLS := tlsCfg
		if spec.tls {
			startTLS = nil
		}
		l.mu.Lock()
		l.listeners = append(l.listeners, ln)
		l.wg.Add(1)
		l.mu.Unlock()
		goSafe("ldap.accept."+spec.name, func() {
			l.acceptLoop(ln, spec.name, startTLS, spec.tls)
		})
		log.Printf("[LDAP] phonebook served on %s (%s)", spec.addr, spec.name)
	}
}

// stop closes all listeners and actively closes all tracked connections so
// disabled/stopped LDAP immediately terminates idle clients and revokes auth.
func (l *LdapDirectory) stop() {
	l.mu.Lock()
	l.stopped = true
	l.invalidateAuthLocked()
	l.bindFailures = map[string]ldapBindFailureState{}
	listeners := l.listeners
	l.listeners = nil
	conns := make([]net.Conn, 0, len(l.conns))
	for c := range l.conns {
		conns = append(conns, c)
	}
	l.conns = map[net.Conn]struct{}{}
	l.mu.Unlock()

	for _, ln := range listeners {
		_ = ln.Close()
	}
	for _, c := range conns {
		_ = c.Close()
	}

	done := make(chan struct{})
	go func() {
		l.wg.Wait()
		close(done)
	}()
	select {
	case <-done:
	case <-time.After(2 * time.Second):
	}
	log.Printf("[LDAP] phonebook stopped")
}

// RunLdapDirectory follows the portal's switch until ctx is cancelled.
func RunLdapDirectory(ctx context.Context, d *sql.DB, envKey string) {
	l := &LdapDirectory{
		load:   func() ([]ldapEntry, error) { return loadLdapEntries(d) },
		envKey: envKey,
		bound:  map[string]bool{},
	}
	syncState := func() {
		s := loadLdapSettings(d, envKey)
		var revokedConns []net.Conn
		l.mu.Lock()
		prev := l.settings
		l.settings = s
		running := len(l.listeners) > 0
		networksChanged := !ldapNetworksEqual(prev, s)
		if s.Password != prev.Password || (!s.Anonymous && prev.Anonymous) || networksChanged {
			l.invalidateAuthLocked()
		}
		if networksChanged && len(l.conns) > 0 {
			for c := range l.conns {
				addr, err := netip.ParseAddr(remoteIPKey(c.RemoteAddr()))
				if err != nil || !clientAllowed(s, addr) {
					revokedConns = append(revokedConns, c)
				}
			}
		}
		l.mu.Unlock()
		for _, c := range revokedConns {
			_ = c.Close()
		}
		switch {
		case s.Enabled && !running:
			l.start()
		case !s.Enabled && running:
			l.stop()
		}
	}
	syncState()
	ticker := time.NewTicker(15 * time.Second)
	defer ticker.Stop()
	for {
		select {
		case <-ctx.Done():
			l.mu.Lock()
			running := len(l.listeners) > 0
			l.mu.Unlock()
			if running {
				l.stop()
			}
			return
		case <-ticker.C:
			syncState()
		}
	}
}
