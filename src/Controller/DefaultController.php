<?php

declare(strict_types=1);

/*
 * This file is part of the Novo SGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Novosga\CustomersBundle\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Exception;
use Novosga\CustomersBundle\NovosgaCustomersBundle;
use Novosga\Entity\ClienteInterface;
use Novosga\Entity\UsuarioInterface;
use Novosga\Form\ClienteType;
use Novosga\Http\Envelope;
use Novosga\Repository\ClienteRepositoryInterface;
use Novosga\Service\ClienteServiceInterface;
use Novosga\Util\DocumentoNormalizer;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Pagerfanta\View\TwitterBootstrap5View;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Customers controller.
 *
 * @author Rogerio Lino <rogeriolino@gmail.com>
 */
#[Route("/", name: "novosga_customers_")]
class DefaultController extends AbstractController
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    #[Route("/", name: "index", methods: ['GET'])]
    public function index(
        Request $request,
        ClienteRepositoryInterface $repository,
    ): Response {
        $queryValue = $request->query->get('q', '');
        $search = is_string($queryValue)
            ? (trim(preg_replace('/\\s+/u', ' ', $queryValue) ?? ''))
            : '';
        $documento = DocumentoNormalizer::normalize($search);
        $digits = preg_replace('/\\D+/', '', $search) ?? '';
        /** @var UsuarioInterface */
        $usuario = $this->getUser();
        $unidade = $usuario->getLotacao()->getUnidade();

        $qb = $repository
            ->createQueryBuilder('e')
            ->select('e')
            ->orderBy('e.nome', 'ASC');

        if ($search !== '') {
            $escapedSearch = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $where = ['e.email LIKE :s ESCAPE \'!\''];
            $qb->setParameter('s', "%{$escapedSearch}%");

            if ($documento !== '') {
                $where[] = 'e.documento LIKE :documento';
                $qb->setParameter('documento', "%{$documento}%");
            }

            if ($digits !== '') {
                $clientesPorProcesso = $this->connection->fetchFirstColumn(
                    <<<'SQL'
                        SELECT DISTINCT resultado.cliente_id
                          FROM (
                                SELECT a.cliente_id
                                  FROM atendimento_processo p
                                  JOIN atendimentos a ON a.id = p.atendimento_id
                                 WHERE REGEXP_REPLACE(p.numero_processo, '[^0-9]', '') LIKE :processo_atual
                                   AND a.unidade_id = :unidade_atual
                                   AND a.cliente_id IS NOT NULL
                                UNION
                                SELECT h.cliente_id
                                  FROM historico_atendimento_processo p
                                  JOIN historico_atendimentos h ON h.id = p.atendimento_id
                                 WHERE REGEXP_REPLACE(p.numero_processo, '[^0-9]', '') LIKE :processo_historico
                                   AND h.unidade_id = :unidade_historico
                                   AND h.cliente_id IS NOT NULL
                               ) resultado
                        SQL,
                    [
                        'processo_atual' => "%{$digits}%",
                        'unidade_atual' => $unidade->getId(),
                        'processo_historico' => "%{$digits}%",
                        'unidade_historico' => $unidade->getId(),
                    ],
                );

                if ($clientesPorProcesso !== []) {
                    $where[] = 'e.id IN (:clientesPorProcesso)';
                    $qb->setParameter('clientesPorProcesso', array_map('intval', $clientesPorProcesso));
                }
            }

            $nameTerms = [];
            $tokens = preg_split('/\\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            foreach ($tokens as $i => $value) {
                $parameter = "name{$i}";
                $nameTerms[] = "UPPER(e.nome) LIKE UPPER(:{$parameter}) ESCAPE '!'";
                $escapedValue = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
                $qb->setParameter($parameter, "%{$escapedValue}%");
            }

            if ($nameTerms !== []) {
                $where[] = '(' . implode(' AND ', $nameTerms) . ')';
            }

            $qb
                ->andWhere('(' . implode(' OR ', $where) . ')')
                ->addSelect('CASE WHEN UPPER(TRIM(e.nome)) = UPPER(:exactName) THEN 0 ELSE 1 END AS HIDDEN exactNameMatch')
                ->setParameter('exactName', $search)
                ->orderBy('exactNameMatch', 'ASC');
        }

        $qb->addOrderBy('e.nome', 'ASC')->addOrderBy('e.id', 'ASC');

        $query = $qb->getQuery();

        $currentPage = max(1, (int) $request->query->get('p'));

        $adapter = new QueryAdapter($query);
        $view = new TwitterBootstrap5View();
        $pagerfanta = new Pagerfanta($adapter);

        $pagerfanta->setCurrentPage($currentPage);

        $path = $this->generateUrl('novosga_customers_index');
        $html = $view->render(
            $pagerfanta,
            function ($page) use ($search, $path) {
                $params = ['p' => $page];
                if ($search !== '') {
                    $params['q'] = $search;
                }

                return $path . '?' . http_build_query($params);
            },
            [
                'proximity' => 3,
                'prev_message' => '←',
                'next_message' => '→',
            ]
        );

        $clientes = $pagerfanta->getCurrentPageResults();

        return $this->render('@NovosgaCustomers/default/index.html.twig', [
            'clientes' => $clientes,
            'paginacao' => $html,
        ]);
    }

    #[Route("/new", name: "new", methods: ['GET', 'POST'])]
    public function add(
        Request $request,
        ClienteServiceInterface $service,
        TranslatorInterface $translator,
    ): Response {
        $entity = $service->build();

        return $this->form($request, $service, $translator, $entity);
    }

    #[Route("/{id}/tickets", name: "tickets", methods: ['GET'])]
    public function tickets(
        ClienteServiceInterface $service,
        int $id,
    ): Response {
        $entity = $service->getById($id);
        if (!$entity) {
            throw $this->createNotFoundException();
        }

        /** @var UsuarioInterface $usuario */
        $usuario = $this->getUser();
        $unidade = $usuario->getLotacao()->getUnidade();
        $atendimentos = $this->findCustomerAttendances($entity->getId(), $unidade->getId());

        return $this->render('@NovosgaCustomers/default/tickets.html.twig', [
            'entity' => $entity,
            'atendimentos' => $atendimentos,
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function findCustomerAttendances(int $clienteId, int $unidadeId): array
    {
        $sql = <<<'SQL'
            SELECT atendimento.*
              FROM (
                    SELECT 'atual' AS origem,
                           a.id, a.dt_cheg, a.dt_cha, a.dt_ini, a.dt_fim, a.status,
                           a.senha_sigla, a.senha_numero, a.observacao_triagem, a.observacao,
                           s.nome AS servico, prioridade.nome AS prioridade,
                           u.nome AS unidade, u.timezone,
                           atendente.login AS atendente,
                           triagem.login AS usuario_triagem,
                           COALESCE(autor_triagem.login, triagem.login) AS observacao_triagem_autor,
                           COALESCE(autor_atendimento.login, atendente.login) AS observacao_atendimento_autor
                      FROM atendimentos a
                      JOIN servicos s ON s.id = a.servico_id
                      JOIN prioridades prioridade ON prioridade.id = a.prioridade_id
                      JOIN unidades u ON u.id = a.unidade_id
                 LEFT JOIN usuarios atendente ON atendente.id = a.usuario_id
                 LEFT JOIN usuarios triagem ON triagem.id = a.usuario_tri_id
                 LEFT JOIN usuarios autor_triagem ON autor_triagem.id = a.observacao_triagem_usuario_id
                 LEFT JOIN usuarios autor_atendimento ON autor_atendimento.id = a.observacao_usuario_id
                     WHERE a.cliente_id = :cliente_atual AND a.unidade_id = :unidade_atual
                    UNION ALL
                    SELECT 'historico' AS origem,
                           h.id, h.dt_cheg, h.dt_cha, h.dt_ini, h.dt_fim, h.status,
                           h.senha_sigla, h.senha_numero, h.observacao_triagem, h.observacao,
                           s.nome AS servico, prioridade.nome AS prioridade,
                           u.nome AS unidade, u.timezone,
                           atendente.login AS atendente,
                           triagem.login AS usuario_triagem,
                           COALESCE(autor_triagem.login, triagem.login) AS observacao_triagem_autor,
                           COALESCE(autor_atendimento.login, atendente.login) AS observacao_atendimento_autor
                      FROM historico_atendimentos h
                      JOIN servicos s ON s.id = h.servico_id
                      JOIN prioridades prioridade ON prioridade.id = h.prioridade_id
                      JOIN unidades u ON u.id = h.unidade_id
                 LEFT JOIN usuarios atendente ON atendente.id = h.usuario_id
                 LEFT JOIN usuarios triagem ON triagem.id = h.usuario_tri_id
                 LEFT JOIN usuarios autor_triagem ON autor_triagem.id = h.observacao_triagem_usuario_id
                 LEFT JOIN usuarios autor_atendimento ON autor_atendimento.id = h.observacao_usuario_id
                     WHERE h.cliente_id = :cliente_historico AND h.unidade_id = :unidade_historico
                   ) atendimento
            ORDER BY atendimento.dt_cheg DESC, atendimento.id DESC
               LIMIT 50
            SQL;

        $atendimentos = $this->connection->fetchAllAssociative($sql, [
            'cliente_atual' => $clienteId,
            'unidade_atual' => $unidadeId,
            'cliente_historico' => $clienteId,
            'unidade_historico' => $unidadeId,
        ]);

        foreach ($atendimentos as &$atendimento) {
            $historico = $atendimento['origem'] === 'historico';
            $tabelaProcessos = $historico ? 'historico_atendimento_processo' : 'atendimento_processo';
            $tabelaCodificados = $historico ? 'historico_atendimentos_codificados' : 'atendimentos_codificados';

            $atendimento['processos'] = array_values(array_map('strval', $this->connection->fetchFirstColumn(
                "SELECT numero_processo FROM {$tabelaProcessos} WHERE atendimento_id = :id ORDER BY id",
                ['id' => $atendimento['id']],
            )));
            $atendimento['subservicos'] = $this->connection->fetchFirstColumn(
                "SELECT s.nome FROM {$tabelaCodificados} c JOIN servicos s ON s.id = c.servico_id "
                . 'WHERE c.atendimento_id = :id ORDER BY s.nome',
                ['id' => $atendimento['id']],
            );
            $atendimento['senha'] = $atendimento['senha_sigla'] . $atendimento['senha_numero'];
            $atendimento['observacaoTriagem'] = $atendimento['observacao_triagem'];
            $atendimento['observacaoTriagemAutor'] = $atendimento['observacao_triagem_autor'];
            $atendimento['observacaoAtendimentoAutor'] = $atendimento['observacao_atendimento_autor'];
            $timezone = new DateTimeZone($atendimento['timezone'] ?: 'UTC');
            foreach (['dt_cheg' => 'dataChegada', 'dt_cha' => 'dataChamada', 'dt_ini' => 'dataInicio', 'dt_fim' => 'dataFim'] as $field => $formatted) {
                $value = $atendimento[$field];
                $atendimento[$formatted] = $value
                    ? (new DateTimeImmutable((string) $value, new DateTimeZone('UTC')))
                        ->setTimezone($timezone)
                        ->format(DATE_ATOM)
                    : null;
            }
        }
        unset($atendimento);

        return $atendimentos;
    }

    #[Route("/{id}/edit", name: "edit", methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        ClienteServiceInterface $service,
        TranslatorInterface $translator,
        ?int $id = null,
    ): Response {
        /** @var UsuarioInterface */
        $usuario = $this->getUser();
        $unidade = $usuario->getLotacao()->getUnidade();

        $entity = $service->getById($id);
        if (!$entity) {
            throw $this->createNotFoundException();
        }

        return $this->form($request, $service, $translator, $entity);
    }

    #[Route("/{id}/informacao-cliente", name: "informacao_cliente", methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function informacaoCliente(
        Request $request,
        ClienteServiceInterface $service,
        int $id,
    ): Response {
        $cliente = $service->getById($id);
        if (!$cliente) {
            throw $this->createNotFoundException();
        }

        $data = json_decode($request->getContent(), true);
        $informacao = is_array($data) ? ($data['informacaoCliente'] ?? null) : null;
        $envelope = new Envelope();

        if (!is_string($informacao)) {
            $envelope->exception(new Exception('Informe o conteúdo da informação do cliente.'));

            return $this->json($envelope, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $informacao = trim($informacao);
        if (mb_strlen($informacao, 'UTF-8') > 200) {
            $envelope->exception(new Exception('A informação do cliente deve ter no máximo 200 caracteres.'));

            return $this->json($envelope, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cliente->setInformacaoCliente($informacao !== '' ? $informacao : null);
        $service->save($cliente);

        $envelope->setData([
            'id' => $cliente->getId(),
            'informacaoCliente' => $cliente->getInformacaoCliente(),
        ]);

        return $this->json($envelope);
    }

    private function form(
        Request $request,
        ClienteServiceInterface $service,
        TranslatorInterface $translator,
        ClienteInterface $entity,
    ): Response {
        $form = $this
            ->createForm(ClienteType::class, $entity)
            ->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $service->save($entity);

                $this->addFlash(
                    'success',
                    $translator->trans(
                        'label.add_success',
                        [],
                        NovosgaCustomersBundle::getDomain(),
                    )
                );

                return $this->redirectToRoute('novosga_customers_edit', [
                    'id' => $entity->getId(),
                ]);
            } catch (Exception $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('@NovosgaCustomers/default/form.html.twig', [
            'entity' => $entity,
            'form' => $form,
        ]);
    }
}
