#!/usr/bin/env bash
set -euo pipefail
export LC_ALL=C
umask 027

estado_dir=/var/lib/vida-sana-monitor
marcador=/var/lib/vida-sana-respaldo/ultimo-exito.json
servidor_ad=192.168.10.2
registro_ad=_ldap._tcp.dc._msdcs.vidasana.test
controlador_ad=srv-ad01.vidasana.test.
unidades=(
    httpd.service php-fpm.service mariadb.service named.service kea-dhcp4.service
    smb.service vsftpd.service sshd.service webmin.service firewalld.service
    samba-horario.timer respaldo-clinica.timer
)

leer_ticks() {
    awk '$1 == "cpu" && NF >= 9 {
        # guest y guest_nice ya se incluyen en user y nice.
        print $2+$3+$4+$5+$6+$7+$8+$9, $5+$6
        exit
    }' OFMT=%.0f /proc/stat
}

cpu() {
    local total_antes inactivo_antes total inactivo
    read -r total_antes inactivo_antes < <(leer_ticks) || return 1
    sleep 0.5
    read -r total inactivo < <(leer_ticks) || return 1
    (( total > total_antes && inactivo >= inactivo_antes )) || return 1
    awk -v total="$((total - total_antes))" -v libre="$((inactivo - inactivo_antes))" \
        'BEGIN { if (libre > total) exit 1; printf "%.1f", 100 * (total - libre) / total }'
}

ram() {
    awk '/^MemTotal:/ { total = $2 } /^MemAvailable:/ { disponible = $2 }
        END {
            if (total <= 0 || disponible == "" || disponible > total) exit 1
            printf "{\"total\":%.0f,\"usado\":%.0f}", total * 1024, (total - disponible) * 1024
        }' /proc/meminfo
}

disco() {
    df -B1 --output=size,used / | awk 'NR == 2 && $1 > 0 && $2 >= 0 && $2 <= $1 {
        printf "{\"total\":%s,\"usado\":%s}", $1, $2
        encontrada = 1
    } END { if (!encontrada) exit 1 }'
}

estado_unidades() {
    local unidad propiedades linea id carga activo subestado resultado
    local -A cargas=() estados=() subestados=()
    # show puede devolver un código distinto de cero si alguna unidad falta.
    propiedades=$(timeout 2s systemctl show --all --no-pager \
        --property=Id,LoadState,ActiveState,SubState "${unidades[@]}" 2>/dev/null) || :
    id= carga= activo= subestado=
    while IFS= read -r linea; do
        case "$linea" in
            Id=*) id=${linea#*=} ;;
            LoadState=*) carga=${linea#*=} ;;
            ActiveState=*) activo=${linea#*=} ;;
            SubState=*) subestado=${linea#*=} ;;
            '')
                if [[ -n $id ]]; then
                    cargas[$id]=$carga
                    estados[$id]=$activo
                    subestados[$id]=$subestado
                fi
                id= carga= activo= subestado=
                ;;
        esac
    done <<< "$propiedades"$'\n'

    for unidad in "${unidades[@]}"; do
        carga=${cargas[$unidad]-}
        activo=${estados[$unidad]-}
        subestado=${subestados[$unidad]-}

        if [[ $carga == not-found ]]; then
            resultado=no_encontrado
        else
            case "$activo:$subestado" in
                active:waiting) resultado=esperando ;;
                active:running)
                    if [[ $unidad == *.timer ]]; then resultado=en_ejecucion; else resultado=activo; fi ;;
                active:*) resultado=activo ;;
                failed:*) resultado=fallido ;;
                inactive:*) resultado=inactivo ;;
                activating:*|deactivating:*|reloading:*|refreshing:*) resultado=transicion ;;
                *) resultado=no_disponible ;;
            esac
        fi
        printf '%s\t%s\n' "$unidad" "$resultado"
    done
}

icmp() {
    local codigo=0
    command -v ping >/dev/null || { printf no_disponible; return; }
    timeout 2s ping -n -c 1 -W 1 "$servidor_ad" >/dev/null 2>&1 || codigo=$?
    case "$codigo" in
        0) printf ok ;;
        1|124) printf sin_respuesta ;;
        *) printf error ;;
    esac
}

dns() {
    local respuesta codigo=0
    respuesta=$(timeout 2s dig -r @"$servidor_ad" "${registro_ad}." SRV \
        +time=1 +tries=1 +noall +comments +answer 2>/dev/null) || codigo=$?
    case "$codigo" in
        9|124) printf sin_respuesta; return ;;
        0) ;;
        *) printf error; return ;;
    esac
    case "$respuesta" in
        *'status: NXDOMAIN,'*) printf no_coincide ;;
        *'status: NOERROR,'*)
            if awk -v registro="${registro_ad}." -v host="$controlador_ad" '
                tolower($1) == registro && $3 == "IN" && $4 == "SRV" &&
                    $7 == 389 && tolower($8) == host { encontrado = 1 }
                END { exit !encontrado }' <<< "$respuesta"; then
                printf ok
            else
                printf no_coincide
            fi ;;
        *) printf error ;;
    esac
}

tcp() {
    local puerto=$1 salida codigo=0
    salida=$(timeout 1s bash -c 'exec 3<>"/dev/tcp/$1/$2"' _ "$servidor_ad" "$puerto" 2>&1) || codigo=$?
    case "$codigo:$salida" in
        0:*) printf ok ;;
        124:*) printf sin_respuesta ;;
        *'Connection refused'*) printf rechazado ;;
        *) printf error ;;
    esac
}

ultimo_respaldo() {
    local metadatos
    [[ -f $marcador && ! -L $marcador ]] || return 1
    metadatos=$(stat -c '%u:%a:%s' -- "$marcador") || return 1
    [[ $metadatos =~ ^0:640:[0-9]{1,4}$ ]] && (( ${metadatos##*:} <= 1024 )) || return 1
    head -c 1025 -- "$marcador" | jq -sce --argjson ahora "$1" '
        if length == 1 and (.[0] | .version == 1 and .estado == "exitoso" and
            (.completado_en | type == "number" and floor == . and . > 0 and . <= $ahora))
        then .[0].completado_en else null end'
}

generado=$(date +%s)
respaldo=$(ultimo_respaldo "$generado" 2>/dev/null) || respaldo=null
cpu_valor=$(cpu) || cpu_valor=null
ram_valor=$(ram) || ram_valor=null
disco_valor=$(disco) || disco_valor=null
uptime_valor=$(awk 'NR == 1 && $1 ~ /^[0-9]+\.[0-9]+$/ { printf "%d", $1; ok = 1 }
    END { if (!ok) exit 1 }' /proc/uptime) || uptime_valor=null
servicios=$(estado_unidades)
icmp_valor=$(icmp)
dns_valor=$(dns)
tcp_dns=$(tcp 53)
tcp_kerberos=$(tcp 88)
tcp_ldap=$(tcp 389)

temporal=$(mktemp -- "$estado_dir/.metricas.XXXXXXXX")
trap 'rm -f -- "$temporal"' EXIT
trap 'exit 1' HUP INT TERM
jq -nce --argjson generado "$generado" --argjson cpu "$cpu_valor" \
    --argjson ram "$ram_valor" --argjson disco "$disco_valor" --argjson uptime "$uptime_valor" \
    --argjson respaldo "$respaldo" --arg servicios "$servicios" \
    --arg icmp "$icmp_valor" --arg dns "$dns_valor" --arg tcp_dns "$tcp_dns" \
    --arg kerberos "$tcp_kerberos" --arg ldap "$tcp_ldap" '
    {
        version: 1, generado_en: $generado, cpu: $cpu, ram: $ram, disco: $disco, uptime: $uptime,
        servicios: ($servicios | split("\n") | map(split("\t") | {key: .[0], value: .[1]}) | from_entries),
        red: {icmp: $icmp, dns: $dns, "53": $tcp_dns, "88": $kerberos, "389": $ldap}, respaldo: $respaldo
    }' > "$temporal"
chmod 0640 "$temporal"
mv -fT -- "$temporal" "$estado_dir/metricas.json"
