<?php
include('conexao.php');

// Iniciar sessão se ainda não iniciada
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Endpoint AJAX para buscar horários livres de uma data
// IMPORTANTE: Deve ficar ANTES do redirect de autenticação para não quebrar o fetch JS
if (isset($_GET['obter_horarios']) && isset($_GET['data'])) {
    header('Content-Type: application/json');

    // Verificar autenticação no AJAX também
    if (!isset($_SESSION['usuario_id'])) {
        http_response_code(401);
        echo json_encode(['erro' => 'Não autenticado']);
        exit;
    }

    $data_selecionada = $_GET['data'];

    // Todos os horários de atendimento da barbearia
    $todos_horarios = ["09:00:00", "10:00:00", "11:00:00", "14:00:00", "15:00:00", "16:00:00", "17:00:00", "18:00:00"];

    // Buscar horários já ocupados nessa data
    $stmt = $conn->prepare("SELECT TIME(data_hora) as hora_ocupada FROM agendamentos WHERE DATE(data_hora) = ? AND status != 'cancelado'");
    $stmt->bind_param("s", $data_selecionada);
    $stmt->execute();
    $result = $stmt->get_result();

    $ocupados = [];
    while ($row = $result->fetch_assoc()) {
        $ocupados[] = $row['hora_ocupada'];
    }
    $stmt->close();

    // Filtrar apenas os horários livres (que não estão no array de ocupados)
    $disponiveis = array_values(array_diff($todos_horarios, $ocupados));

    echo json_encode($disponiveis);
    exit;
}

// Bloquear acesso não autenticado (redirecionar para cadastro com aviso)
if (!isset($_SESSION['usuario_id'])) {
    header("Location: login.php?aba=cadastro&aviso=agendamento");
    exit;
}

include('header.php');

$mensagem = "";
$classe_mensagem = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $nome = $_POST['nome'];
    $telefone = $_POST['telefone'];
    $servico = $_POST['servico'];
    $data = $_POST['data'];
    $hora = $_POST['hora'];

    $data_hora_agendamento = "$data $hora";
    $verificar = $conn->prepare("SELECT id FROM agendamentos WHERE data_hora = ? AND status != 'cancelado'");
    $verificar->bind_param("s", $data_hora_agendamento);
    $verificar->execute();
    $resultado = $verificar->get_result();

    if ($resultado->num_rows > 0) {
        $mensagem = "❌ Desculpe, este horário já está reservado. Escolha outro!";
        $classe_mensagem = "erro";
    } else {
        $usuario_id = $_SESSION['usuario_id'];

        // 1. Obter o plano de assinatura ativo do usuário
        $plano_ativo = null;
        $stmt_plano = $conn->prepare("SELECT plano FROM assinaturas WHERE usuario_id = ? ORDER BY data_assinatura DESC LIMIT 1");
        $stmt_plano->bind_param("i", $usuario_id);
        $stmt_plano->execute();
        $res_plano = $stmt_plano->get_result();
        if ($res_plano->num_rows > 0) {
            $plano_ativo = $res_plano->fetch_assoc()['plano'];
        }
        $stmt_plano->close();

        // 2. Definir o intervalo do mês atual
        $inicio_mes = date('Y-m-01 00:00:00');
        $fim_mes = date('Y-m-t 23:59:59');

        // 3. Contabilizar agendamentos gratuitos (valor = 0.00) consumidos no mês atual
        $total_cabelo_mes = 0;
        $total_barba_mes = 0;

        $stmt_uso = $conn->prepare("
            SELECT servico, COUNT(*) as total 
            FROM agendamentos 
            WHERE usuario_id = ? 
              AND valor = 0.00 
              AND status != 'cancelado' 
              AND data_hora BETWEEN ? AND ?
            GROUP BY servico
        ");
        $stmt_uso->bind_param("iss", $usuario_id, $inicio_mes, $fim_mes);
        $stmt_uso->execute();
        $res_uso = $stmt_uso->get_result();
        while ($row = $res_uso->fetch_assoc()) {
            if ($row['servico'] === 'Cabelo') {
                $total_cabelo_mes += $row['total'];
            } elseif ($row['servico'] === 'Barba') {
                $total_barba_mes += $row['total'];
            } elseif ($row['servico'] === 'Combo') {
                $total_cabelo_mes += $row['total'];
                $total_barba_mes += $row['total'];
            }
        }
        $stmt_uso->close();

        // 4. Aplicar regras de preços e limites por plano
        $valor = 0.00;
        $permitido = true;
        $erro_limite = "";

        if ($plano_ativo === 'Plano Cavalheiro') {
            if ($servico === 'Cabelo') {
                if ($total_cabelo_mes >= 2) {
                    $permitido = false;
                    $erro_limite = "❌ Limite mensal atingido! Seu Plano Cavalheiro permite no máximo 2 cortes de cabelo gratuitos por mês. Fale com a recepção para agendar serviços avulsos.";
                } else {
                    $valor = 0.00;
                }
            } else {
                // Barba ou Combo não cobertos por esse plano -> Cobrança cheia
                $valor = ($servico === 'Barba') ? 30.00 : 65.00;
            }
        } elseif ($plano_ativo === 'Plano Lenhador') {
            if ($servico === 'Barba') {
                if ($total_barba_mes >= 3) {
                    $permitido = false;
                    $erro_limite = "❌ Limite mensal atingido! Seu Plano Lenhador permite no máximo 3 manutenções de barba gratuitas por mês. Fale com a barbearia para serviços avulsos.";
                } else {
                    $valor = 0.00;
                }
            } else {
                // Cabelo ou Combo não cobertos -> Cobrança cheia
                $valor = ($servico === 'Cabelo') ? 40.00 : 65.00;
            }
        } elseif ($plano_ativo === 'Plano VIP Style') {
            // Tudo grátis e ilimitado
            if ($servico === 'Cabelo' || $servico === 'Barba' || $servico === 'Combo') {
                $valor = 0.00;
            }
        } else {
            // Sem plano -> Valores padrão
            if ($servico === 'Cabelo') $valor = 40.00;
            elseif ($servico === 'Barba') $valor = 30.00;
            elseif ($servico === 'Combo') $valor = 65.00;
        }

        if (!$permitido) {
            $mensagem = $erro_limite;
            $classe_mensagem = "erro";
        } else {
            // Salvar no banco (status padrão 'pendente', data_hora unificada)
            $salvar = $conn->prepare("INSERT INTO agendamentos (usuario_id, nome, telefone, servico, valor, data_hora, status) VALUES (?, ?, ?, ?, ?, ?, 'pendente')");
            $salvar->bind_param("isssds", $usuario_id, $nome, $telefone, $servico, $valor, $data_hora_agendamento);

            if ($salvar->execute()) {
                $mensagem = "✅ Agendamento realizado com sucesso! Aguarde a confirmação do barbeiro.";
                $classe_mensagem = "sucesso";
            } else {
                $mensagem = "❌ Erro ao agendar. Tente novamente.";
                $classe_mensagem = "erro";
            }
            $salvar->close();
        }
    }
    $verificar->close();
}
?>

<section id="agendar" class="secao-escura secao-interna">
    <h2>Faça seu Agendamento</h2>
    <p>Rápido, prático e sem filas de espera.</p>

    <div class="container-agenda">
        <?php if (!empty($mensagem)): ?>
            <div class="alerta <?php echo $classe_mensagem; ?>">
                <?php echo $mensagem; ?>
            </div>
        <?php endif; ?>

        <form action="agendamento.php" method="POST" onsubmit="return validarData()">
            <div class="form-group">
                <label for="nome">Seu Nome:</label>
                <input type="text" id="nome" name="nome" required placeholder="Digite seu nome completo" value="<?php
                                                                                                                if ($classe_mensagem == 'erro') {
                                                                                                                    echo htmlspecialchars($nome);
                                                                                                                } elseif (isset($_SESSION['usuario_nome'])) {
                                                                                                                    echo htmlspecialchars($_SESSION['usuario_nome']);
                                                                                                                }
                                                                                                                ?>">
            </div>

            <div class="form-group">
                <label for="telefone">WhatsApp:</label>
                <input
                    type="tel"
                    id="telefone"
                    name="telefone"
                    required
                    placeholder="(00) 99999-9999"
                    maxlength="15"
                    value="<?php echo ($classe_mensagem == 'erro') ? htmlspecialchars($telefone) : ''; ?>">
            </div>

            <div class="form-group">
                <label for="servico">Serviço Desejado:</label>
                <select id="servico" name="servico" required>
                    <option value="">Selecione...</option>
                    <option value="Cabelo" <?php echo ($classe_mensagem == 'erro' && $servico == 'Cabelo') ? 'selected' : ''; ?>>Apenas Cabelo - R$ 40,00</option>
                    <option value="Barba" <?php echo ($classe_mensagem == 'erro' && $servico == 'Barba') ? 'selected' : ''; ?>>Apenas Barba - R$ 30,00</option>
                    <option value="Combo" <?php echo ($classe_mensagem == 'erro' && $servico == 'Combo') ? 'selected' : ''; ?>>Cabelo & Barba - R$ 65,00</option>
                </select>
            </div>

            <div class="form-group">
                <label for="data">Data:</label>
                <input type="date" id="data" name="data" required value="<?php echo ($classe_mensagem == 'erro') ? htmlspecialchars($data) : ''; ?>">
            </div>

            <div class="form-group">
                <label for="hora">Horário:</label>
                <select id="hora" name="hora" required disabled>
                    <option value="">Selecione uma data primeiro...</option>
                </select>
            </div>

            <button type="submit" class="btn btn-full">CONFIRMAR AGENDAMENTO</button>
        </form>
    </div>
</section>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Fazer a mensagem de alerta sumir suavemente após 4 segundos
        const alerta = document.querySelector('.alerta');
        if (alerta) {
            setTimeout(function() {
                alerta.classList.add('fade-out');
                // Remover o elemento do layout após a transição terminar
                setTimeout(function() {
                    alerta.remove();
                }, 500);
            }, 4000);
        }

        const inputData = document.getElementById('data');
        const selectHora = document.getElementById('hora');

        // Impedir seleção de dias anteriores a hoje no calendário nativo
        const hoje = new Date().toISOString().split('T')[0];
        inputData.setAttribute('min', hoje);

        // Função para carregar dinamicamente os horários livres via AJAX
        function atualizarHorarios() {
            const dataSelecionada = inputData.value;

            if (!dataSelecionada) {
                selectHora.innerHTML = '<option value="">Selecione uma data primeiro...</option>';
                selectHora.disabled = true;
                return;
            }

            selectHora.innerHTML = '<option value="">Buscando horários disponíveis...</option>';
            selectHora.disabled = true;

            fetch(`agendamento.php?obter_horarios=1&data=${dataSelecionada}`)
                .then(response => {
                    if (response.status === 401) {
                        window.location.href = 'login.php?aba=cadastro&aviso=agendamento';
                        throw new Error('Não autenticado');
                    }
                    if (!response.ok) throw new Error('Erro na requisição');
                    return response.json();
                })
                .then(horariosLivres => {
                    selectHora.innerHTML = '';

                    if (horariosLivres.length === 0) {
                        const option = document.createElement('option');
                        option.value = '';
                        option.textContent = '❌ Nenhum horário livre para este dia';
                        selectHora.appendChild(option);
                        selectHora.disabled = true;
                    } else {
                        const optionDefault = document.createElement('option');
                        optionDefault.value = '';
                        optionDefault.textContent = 'Selecione o horário...';
                        selectHora.appendChild(optionDefault);

                        horariosLivres.forEach(hora => {
                            const option = document.createElement('option');
                            option.value = hora;
                            // Formata o horário de "14:00:00" para "14:00"
                            option.textContent = hora.substring(0, 5);
                            selectHora.appendChild(option);
                        });

                        selectHora.disabled = false;
                    }
                })
                .catch(error => {
                    console.error('Erro ao buscar horários:', error);
                    selectHora.innerHTML = '<option value="">Erro ao carregar horários</option>';
                    selectHora.disabled = true;
                });
        }

        // Monitorar mudança na data
        inputData.addEventListener('change', atualizarHorarios);

        // Se a página for recarregada e já possuir uma data pré-selecionada
        if (inputData.value) {
            atualizarHorarios();
        }
    });

    function validarData() {
        const dataSelecionada = document.getElementById('data').value;
        const dataAtual = new Date();
        dataAtual.setHours(0, 0, 0, 0);

        const dataInserida = new Date(dataSelecionada + 'T00:00:00');

        if (dataInserida < dataAtual) {
            alert("Você não pode agendar em um dia que já passou!");
            return false;
        }
        return true;
    }

    document.getElementById('telefone').addEventListener('input', function(e) {
        let sistema = e.target.value;

        // Remove tudo o que não for número
        sistema = sistema.replace(/\D/g, "");

        // Se não houver nada digitado, limpa o campo
        if (sistema.length === 0) {
            e.target.value = "";
            return;
        }

        // Aplica a formatação dinamicamente de acordo com a quantidade de números
        if (sistema.length <= 2) {
            // Digitando o DDD: (11
            e.target.value = "(" + sistema;
        } else if (sistema.length <= 6) {
            // Digitando os primeiros números: (11) 9999
            e.target.value = "(" + sistema.substring(0, 2) + ") " + sistema.substring(2);
        } else {
            // Digitando o número completo com hífen: (11) 99999-9999
            e.target.value = "(" + sistema.substring(0, 2) + ") " + sistema.substring(2, 7) + "-" + sistema.substring(7, 11);
        }
    });
</script>
</body>

</html>